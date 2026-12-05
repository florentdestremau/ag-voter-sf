import { expect, test } from '@playwright/test';
import {
    activateQuestion, addParticipants, addQuestion, claimName, createSession, expectNotReloaded, markPage,
    newAdmin, newMember, openSession, questionCard, vote, waitForStreams,
} from './helpers';

test('l\'admin voit en direct les prises de nom, départs, libérations et retraits', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand', 'Clara Petit']);
    const frame = admin.page.locator('#participants-frame');
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('0');
    await expect(admin.page.getByTestId('participants-count')).toHaveText('3');
    await markPage(admin.page);
    await waitForStreams(admin.page);

    const alice = await newMember(browser);
    const bob = await newMember(browser);
    await claimName(alice.page, session, 'Alice Martin');
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('1');
    await expect(frame.locator('li', { hasText: 'Alice Martin' }).locator('[data-status=claimed]')).toBeVisible();

    await claimName(bob.page, session, 'Bob Durand');
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('2');

    // Départ volontaire
    await alice.page.getByRole('button', { name: /Quitter/ }).click();
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('1');
    await expect(frame.locator('li', { hasText: 'Alice Martin' }).locator('[data-status=free]')).toBeVisible();

    // Libération par l'admin : la page de Bob change toute seule
    await frame.locator('li', { hasText: 'Bob Durand' }).getByTitle('Libérer ce nom').click();
    await expect(bob.page.getByTestId('released')).toBeVisible();
    await expect(bob.page.getByText('Votre nom a été libéré')).toBeVisible();
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('0');

    // Bob choisit à nouveau son nom depuis son écran
    await bob.page.getByRole('link', { name: 'Choisir mon nom' }).click();
    await bob.page.locator('li[data-participant="Bob Durand"]').getByRole('button').click();
    await expect(bob.page).toHaveURL(/\/p\/[0-9a-f]+$/);
    await expect(admin.page.getByTestId('claimed-count')).toHaveText('1');

    // Retrait par l'admin : la page de Bob l'indique en direct
    await frame.locator('li', { hasText: 'Bob Durand' }).locator('form').last().getByRole('button').click();
    await expect(admin.page.getByTestId('participants-count')).toHaveText('2');
    await expect(bob.page.getByText('Vous avez été retiré de la session')).toBeVisible();
});

test('l\'admin suit les votes en direct, y compris quand un participant est ajouté en cours de question', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const names = ['Alice Martin', 'Bob Durand', 'Clara Petit'];
    const session = await createSession(admin.page, names);
    await addQuestion(admin.page, session, 'Adoptez-vous la résolution ?');
    await openSession(admin.page);

    const members = [];
    for (const name of names) {
        const member = await newMember(browser);
        await claimName(member.page, session, name);
        members.push(member);
    }
    await activateQuestion(admin.page, 'Adoptez-vous la résolution ?');
    for (const member of members) {
        await expect(member.page.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();
    }

    const card = questionCard(admin.page, 'Adoptez-vous la résolution ?');
    await expect(card.getByText('0/3')).toBeVisible();
    await markPage(admin.page);
    await waitForStreams(admin.page);

    await vote(members[0].page, 'Pour');
    await expect(card.getByText('1/3')).toBeVisible();

    await vote(members[1].page, 'Contre');
    await expect(card.getByText('2/3')).toBeVisible();

    // Un nouvel invité ajouté pendant le vote : le total attendu passe à 4 sans recharger
    await addParticipants(admin.page, ['Denis Roux']);
    await expect(card.getByText('2/4')).toBeVisible();

    await vote(members[2].page, 'Pour');
    await expect(card.getByText('3/4')).toBeVisible();
    await expect(card.getByText(/Pour\s*2 \(67%\)/)).toBeVisible();
    await expectNotReloaded(admin.page);
});

test('le même membre sur deux onglets : le vote fait dans l\'un est vu dans l\'autre', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin']);
    await addQuestion(admin.page, session, 'Question double onglet');
    await openSession(admin.page);

    const tabA = await newMember(browser);
    await claimName(tabA.page, session, 'Alice Martin');
    const tabB = await tabA.context.newPage();
    await tabB.goto(tabA.page.url());

    await activateQuestion(admin.page, 'Question double onglet');
    await expect(tabA.page.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();
    await expect(tabB.getByRole('button', { name: /Soumettre mon vote/ })).toBeVisible();
    await waitForStreams(tabB);

    await vote(tabA.page, 'Pour');
    await expect(tabB.getByText('Vous avez déjà voté sur cette question')).toBeVisible();
});
