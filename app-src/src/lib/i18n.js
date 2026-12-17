// Translations through WordPress (wp-i18n, text domain "mellodesk"). Every new screen uses these from 1.2.0 on,
// so the rest of the app can follow in 1.6.0 (MEL roadmap item 9). Falls back to English outside WordPress (tests).
const wpI18n = () => (typeof window !== 'undefined' && window.wp && window.wp.i18n) || null;

export const __ = (text) => (wpI18n() ? wpI18n().__(text, 'mellodesk') : text);

/** sprintf-style: _s('Connected to %s', name). Only %s and %d, in order. */
export function _s(text, ...args) {
  const t = __(text);
  if (wpI18n() && wpI18n().sprintf) return wpI18n().sprintf(t, ...args);
  let i = 0;
  return t.replace(/%[sd]/g, () => String(args[i++]));
}
