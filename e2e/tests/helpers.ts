import { Browser, BrowserContext, Page, expect } from '@playwright/test';

export const ADMIN_USER = process.env.E2E_ADMIN_USER ?? 'admin';
export const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'admin';

export interface Actor {
    context: BrowserContext;
    page: Page;
}

export interface SessionInfo {
    id: string;
    name: string;
    shareUrl: string;
}

let counter = 0;
export function uniqueName(prefix: string): string {
    counter += 1;
    return `${prefix} ${Date.now().toString(36)}-${process.pid}-${counter}`;
}

async function newActor(browser: Browser): Promise<Actor> {
    const context = await browser.newContext();
    const page = await context.newPage();
    // Toutes les confirmations (« Vous êtes bien … ? », « Fermer la session ? ») sont acceptées.
    page.on('dialog', (dialog) => dialog.accept());
    return { context, page };
}

export async function newAdmin(browser: Browser): Promise<Actor> {
    const actor = await newActor(browser);
    await actor.page.goto('/login');
    await actor.page.fill('#username', ADMIN_USER);
    await actor.page.fill('#password', ADMIN_PASSWORD);
    await actor.page.click('button[type=submit]');
    await expect(actor.page).toHaveURL(/\/admin/);
    return actor;
}

export async function newMember(browser: Browser): Promise<Actor> {
    return newActor(browser);
}

/** Crée une session avec ses participants (un nom par ligne) et renvoie ses identifiants. */
export async function createSession(admin: Page, names: string[]): Promise<SessionInfo> {
    const name = uniqueName('E2E');
    await admin.goto('/admin/sessions/new');
    await admin.locator('form input[type=text]').first().fill(name);
    await admin.getByRole('button', { name: 'Créer' }).click();
    await expect(admin).toHaveURL(/\/admin\/sessions\/\d+$/);
    const id = admin.url().split('/').pop() as string;
    const shareUrl = await admin.locator('#shareLink').inputValue();
    const info = { id, name, shareUrl };
    if (names.length > 0) {
        await addParticipants(admin, names);
    }
    return info;
}

export async function addParticipants(admin: Page, names: string[]): Promise<void> {
    await admin.locator('textarea[name=names]').fill(names.join('\n'));
    await admin.getByRole('button', { name: /Ajouter/ }).click();
    for (const name of names) {
        await expect(admin.locator('#participants-frame')).toContainText(name);
    }
}

export async function addQuestion(admin: Page, session: SessionInfo, text: string): Promise<void> {
    await admin.goto(`/admin/sessions/${session.id}/questions/new`);
    await admin.locator('textarea').first().fill(text);
    await admin.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(admin.locator('.card', { hasText: text }).first()).toBeVisible();
}

export async function openSession(admin: Page): Promise<void> {
    await admin.getByRole('button', { name: 'Ouvrir la session' }).click();
    await expect(admin.getByText('En cours', { exact: true }).first()).toBeVisible();
}

export async function closeSession(admin: Page): Promise<void> {
    await admin.getByRole('button', { name: 'Fermer la session' }).click();
    await expect(admin.getByText('Terminée', { exact: true }).first()).toBeVisible();
}

export function questionCard(admin: Page, text: string) {
    return admin.locator('.card', { hasText: text }).filter({ has: admin.locator('.card-header') }).last();
}

export async function activateQuestion(admin: Page, text: string): Promise<void> {
    await questionCard(admin, text).getByRole('button', { name: 'Activer' }).click();
    await expect(questionCard(admin, text).getByText('Active', { exact: true })).toBeVisible();
}

export async function closeQuestion(admin: Page, text: string): Promise<void> {
    await questionCard(admin, text).getByRole('button', { name: /Fermer & résultats/ }).click();
    await expect(questionCard(admin, text).getByText('Fermée', { exact: true })).toBeVisible();
}

/** Un membre ouvre le lien de partage et se désigne dans la liste. */
export async function claimName(member: Page, session: SessionInfo, name: string): Promise<void> {
    await member.goto(session.shareUrl);
    await member.locator('li[data-participant]', { hasText: name }).getByRole('button').click();
    await expect(member).toHaveURL(/\/p\/[0-9a-f]+$/);
}

export async function vote(member: Page, choice: string): Promise<void> {
    await member.locator('label', { hasText: choice }).first().click();
    await member.getByRole('button', { name: /Soumettre mon vote/ }).click();
}

/**
 * Pose un marqueur dans la page : s'il a disparu après un événement, c'est que la page entière
 * a été rechargée (donc que ce n'était pas du temps réel).
 */
export async function markPage(page: Page): Promise<void> {
    await page.evaluate(() => {
        (window as unknown as { __e2eMarker: string }).__e2eMarker = 'alive';
    });
}

export async function expectNotReloaded(page: Page): Promise<void> {
    const marker = await page.evaluate(() => (window as unknown as { __e2eMarker?: string }).__e2eMarker);
    expect(marker, 'la page a été rechargée en entier : ce n\'est pas du temps réel').toBe('alive');
}

/** Attend que la connexion Mercure (EventSource) soit établie avant de déclencher l'événement. */
export async function waitForStreams(page: Page): Promise<void> {
    await page.waitForTimeout(1500);
}
