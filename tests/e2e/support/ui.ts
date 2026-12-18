import { expect, type Locator, type Page } from '@playwright/test';
import path from 'node:path';
import { FIXTURES, PASSWORD } from './env';

let counter = 0;

export function uid(prefix: string): string {
    counter += 1;
    return `${prefix} ${Date.now().toString(36)}${counter}`;
}

export function code(prefix: string): string {
    counter += 1;
    return `${prefix}_${Date.now().toString(36)}${counter}`;
}

export function fixture(name: string): string {
    return path.join(FIXTURES, name);
}

export async function login(page: Page, email: string, password = PASSWORD): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Přihlásit' }).click();
}

export function documentsTotal(page: Page): Locator {
    return page.locator('[data-card="documents-total"]');
}

export async function readTotal(page: Page): Promise<number> {
    await page.goto('/dashboard');
    const value = documentsTotal(page);
    await expect(value).toHaveText(/^\d[\d\s ]*$/);
    return Number((await value.innerText()).replace(/\D/g, ''));
}

export async function openNewDocument(page: Page, typeName: string): Promise<void> {
    await page.goto('/documents/create');
    await page.locator('#document-type').selectOption({ label: typeName });
}

export async function fillContract(page: Page, name: string, number = 'S-1', department = 'Finance'): Promise<void> {
    await openNewDocument(page, 'Smlouva');
    await page.locator('#document-name').fill(name);
    await page.locator('#document-department').selectOption({ label: department });
    await page.locator('#meta-contract_number').fill(number);
}

export async function createContract(page: Page, name: string, department = 'Finance'): Promise<number> {
    await fillContract(page, name, 'S-'.concat(name.slice(-4)), department);
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    return Number(page.url().split('/').pop());
}

export function row(page: Page, text: string): Locator {
    return page.locator('tbody tr').filter({ hasText: text });
}

export function fieldError(page: Page, inputSelector: string): Locator {
    return page.locator(inputSelector).locator('xpath=ancestor::div[1]').locator('.field-error').first();
}

/**
 * Answers the confirmation dialog of the application (milestone 17, part G: an in-page dialog with an icon by severity
 * instead of the browser's window.confirm, same choice of Potvrdit / Zrušit).
 */
export async function confirmDialog(page: Page, accept = true): Promise<void> {
    const dialog = page.locator('#confirm-dialog');
    await expect(dialog).toBeVisible();
    await dialog.locator(accept ? '#confirm-dialog-ok' : '#confirm-dialog-cancel').click();
    await expect(dialog).toBeHidden();
}
