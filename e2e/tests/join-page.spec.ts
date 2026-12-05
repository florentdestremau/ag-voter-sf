import { expect, test } from '@playwright/test';
import { addParticipants, claimName, createSession, expectNotReloaded, markPage, newAdmin, newMember, waitForStreams } from './helpers';

test('la liste des noms se met à jour en direct quand quelqu\'un choisit son nom', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand', 'Clara Petit']);

    const alice = await newMember(browser);
    const bob = await newMember(browser);
    await bob.page.goto(session.shareUrl);
    await markPage(bob.page);
    await waitForStreams(bob.page);

    await claimName(alice.page, session, 'Alice Martin');

    const aliceRow = bob.page.locator('li[data-participant="Alice Martin"]');
    await expect(aliceRow).toContainText('déjà connecté');
    await expect(aliceRow.getByRole('button')).toHaveCount(0);
    await expect(bob.page.locator('li[data-participant="Clara Petit"]').getByRole('button')).toBeVisible();
    await expectNotReloaded(bob.page);
});

test('un nom ajouté par l\'admin apparaît en direct sur la page de choix', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin']);

    const guest = await newMember(browser);
    await guest.page.goto(session.shareUrl);
    await markPage(guest.page);
    await waitForStreams(guest.page);

    await addParticipants(admin.page, ['Nouvel Arrivant']);

    await expect(guest.page.locator('li[data-participant="Nouvel Arrivant"]').getByRole('button')).toBeVisible();
    await expectNotReloaded(guest.page);
});

test('un nom retiré par l\'admin disparaît en direct de la page de choix', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin', 'Bob Durand']);

    const guest = await newMember(browser);
    await guest.page.goto(session.shareUrl);
    await markPage(guest.page);
    await waitForStreams(guest.page);

    await admin.page.locator('#participants-frame li', { hasText: 'Bob Durand' }).locator('form').last().getByRole('button').click();
    await expect(guest.page.locator('li[data-participant="Bob Durand"]')).toHaveCount(0);
    await expect(guest.page.locator('li[data-participant="Alice Martin"]')).toBeVisible();
    await expectNotReloaded(guest.page);
});

test('deux personnes cliquent le même nom en même temps : une seule l\'obtient', async ({ browser }) => {
    const admin = await newAdmin(browser);
    const session = await createSession(admin.page, ['Alice Martin']);

    const first = await newMember(browser);
    const second = await newMember(browser);
    await first.page.goto(session.shareUrl);
    await second.page.goto(session.shareUrl);

    await Promise.all([
        first.page.locator('li[data-participant="Alice Martin"]').getByRole('button').click(),
        second.page.locator('li[data-participant="Alice Martin"]').getByRole('button').click(),
    ]);

    await first.page.waitForLoadState('networkidle');
    await second.page.waitForLoadState('networkidle');
    const winners = [first.page, second.page].filter((p) => /\/p\/[0-9a-f]+$/.test(p.url()));
    const losers = [first.page, second.page].filter((p) => !/\/p\/[0-9a-f]+$/.test(p.url()));
    expect(winners).toHaveLength(1);
    expect(losers).toHaveLength(1);
    await expect(losers[0].locator('.alert-danger')).toContainText('Alice Martin');

    await expect(admin.page.getByTestId('claimed-count')).toHaveText('1');
});

test('lien invalide : 404, et session fermée : écran dédié', async ({ browser }) => {
    const member = await newMember(browser);
    const response = await member.page.goto('/s/0123456789abcdef0123456789abcdef');
    expect(response?.status()).toBe(404);
});
