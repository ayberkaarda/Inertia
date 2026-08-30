// Motorun dondurdugu bilesenler [0, 1] araliginda; arayuzde yuzde olarak
// gosteriliyor. Tek satirlik bir yardimci, cunku dort yerde tekrarlaniyor.
export const toPercent = (value) => `${Math.round((value ?? 0) * 100)}%`;
