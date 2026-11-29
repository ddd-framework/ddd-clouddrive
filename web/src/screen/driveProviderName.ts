/** The product name of a provider (never translated); an unknown provider reads as its code (`FAKE` → `Fake`). */
export const externalDriveProviderNameOf = (provider: string | null | undefined): string => {
  const code = (provider ?? '').trim();
  if (code === 'GOOGLE' || code === '') return 'Google Drive';
  return code.charAt(0).toUpperCase() + code.slice(1).toLowerCase();
};
