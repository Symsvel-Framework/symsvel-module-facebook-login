import { generatedTranslation } from '#lib/i18n/generated-translations.js';
import en from '#lib/translations/facebook-login/en.js';

type Key = keyof typeof en;
export function facebookLabels(language: string): Record<Key, string> {
  return Object.fromEntries(Object.entries(en).map(([key, value]) => [
    key, generatedTranslation(language, 'app.facebook-login.' + key) ?? value
  ])) as Record<Key, string>;
}
