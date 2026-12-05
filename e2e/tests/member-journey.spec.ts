import { expect, test } from '@playwright/test';
import {
    activateQuestion, addQuestion, claimName, closeQuestion, closeSession, createSession, expectNotReloaded,
    markPage, newAdmin, newMember, openSession, vote, waitForStreams,
} from './helpers';

test('parcours membre complet, mis à jour en temps réel sans rechargement', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand']);
    await addQuestion(admin.page, session, 'Approuvez-vous le budget ?');
    await addQuestion(admin.page, session, 'Élisez-vous le président ?');

    const alice = await newMember(browser);
    await claimName(alice.page, session, 'Alice Martin');
    await expect(alice.page.getByText('Salle d\'attente')).toBeVisible();
    await markPage(alice.page);
    await waitForStreams(alice.page);

    // 1. L'admin ouvre la session -> le membre quitte la salle d'attente
    await openSession(admin.page);
    await expect(alice.page.getByText('En attente d\'une question')).toBeVisible();

    // 2. L'admin active une question -> le formulaire de vote apparaît
    await activateQuestion(admin.page, 'Approuvez-vous le budget ?');
    await expect(alice.page.getByText('Approuvez-vous le budget ?')).toBeVisible();
    await expect(alice.page.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();

    // 3. Le membre vote -> confirmation
    await vote(alice.page, 'Pour');
    await expect(alice.page.getByText('Vous avez déjà voté sur cette question')).toBeVisible();
    await markPage(alice.page);

    // 4. L'admin ferme la question -> les résultats arrivent chez le membre
    await closeQuestion(admin.page, 'Approuvez-vous le budget ?');
    await expect(alice.page.getByText('Questions fermées')).toBeVisible();
    await expect(alice.page.getByText('1 vote(s)')).toBeVisible();
    await expect(alice.page.getByText('En attente d\'une question')).toBeVisible();

    // 5. Deuxième question : le formulaire revient tout seul
    await activateQuestion(admin.page, 'Élisez-vous le président ?');
    await expect(alice.page.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();
    await expect(alice.page.getByText('Élisez-vous le président ?').first()).toBeVisible();

    // 6. L'admin termine la session -> écran de fin
    await closeSession(admin.page);
    await expect(alice.page.getByText('Session terminée')).toBeVisible();
    await expectNotReloaded(alice.page);
});

test('un retardataire voit immédiatement la question active et les résultats déjà fermés', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Retardataire Rémi']);
    await addQuestion(admin.page, session, 'Première question');
    await addQuestion(admin.page, session, 'Seconde question');
    await openSession(admin.page);

    const alice = await newMember(browser);
    await claimName(alice.page, session, 'Alice Martin');
    await activateQuestion(admin.page, 'Première question');
    await vote(alice.page, 'Contre');
    await closeQuestion(admin.page, 'Première question');
    await activateQuestion(admin.page, 'Seconde question');

    const late = await newMember(browser);
    await claimName(late.page, session, 'Retardataire Rémi');
    await expect(late.page.getByText('Seconde question').first()).toBeVisible();
    await expect(late.page.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();
    await expect(late.page.getByText('Questions fermées')).toBeVisible();
    await expect(late.page.getByText('Première question')).toBeVisible();
});

test('reconnexion automatique sur le même appareil, nom grisé sur un autre', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand']);

    const alice = await newMember(browser);
    await claimName(alice.page, session, 'Alice Martin');
    const personalUrl = alice.page.url();

    // Même appareil : le lien de partage renvoie directement à son espace
    await alice.page.goto(session.shareUrl);
    await expect(alice.page).toHaveURL(personalUrl);

    // Autre appareil : son nom est pris, l'autre reste disponible
    const other = await newMember(browser);
    await other.page.goto(session.shareUrl);
    await expect(other.page.locator('li[data-participant="Alice Martin"]')).toContainText('déjà connecté');
    await expect(other.page.locator('li[data-participant="Bob Durand"]').getByRole('button')).toBeVisible();

    // Lien personnel sur un autre appareil = même personne, pas de nouvelle prise de nom
    await other.page.goto(personalUrl);
    await expect(other.page.getByText('Alice Martin')).toBeVisible();
});

test('quitter libère le nom, visible tout de suite sur la page de choix des autres', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand']);

    const alice = await newMember(browser);
    await claimName(alice.page, session, 'Alice Martin');

    const watcher = await newMember(browser);
    await watcher.page.goto(session.shareUrl);
    await markPage(watcher.page);
    await waitForStreams(watcher.page);
    await expect(watcher.page.locator('li[data-participant="Alice Martin"]')).toContainText('déjà connecté');

    await alice.page.getByRole('button', { name: /Quitter/ }).click();
    await expect(alice.page).toHaveURL(/\/s\//);

    await expect(watcher.page.locator('li[data-participant="Alice Martin"]').getByRole('button')).toBeVisible();
    await expectNotReloaded(watcher.page);
});
