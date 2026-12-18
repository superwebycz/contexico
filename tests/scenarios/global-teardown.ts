import { localeScript } from './global-setup';

/**
 * Puts back the language of the SCENARIO_EMAIL account and the default language of the instance saved by globalSetup
 * (milestone 21, part D1). It also runs when globalSetup failed after saving; without a saved state it does nothing.
 */
export default async function globalTeardown(): Promise<void> {
    localeScript('restore');
}
