import type { Locator, Page } from '@shopware-ag/acceptance-test-suite';
import { PageObject } from '@shopware-ag/acceptance-test-suite';

export class AdminLogin implements PageObject {
    public readonly page: Page;

    public readonly loginButton: Locator;

    constructor(page: Page) {
        this.page = page;
        this.loginButton = page.getByRole('button', { name: /log in|anmelden/i });
    }

    url(): string {
        return '#/login';
    }
}
