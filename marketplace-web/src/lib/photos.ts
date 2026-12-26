/**
 * The site's own pictures, in public/media as <name>-480.avif, <name>-960.avif and <name>-960.webp. Where each one came from and its licence:
 * documentation/DESIGN_ASSETS_AND_ATTRIBUTION.md. They show a kind of care, never a listed hospital, doctor or patient, so none belongs on a
 * listing. The value is the part to keep when a frame crops the picture. The files are cached for a month: give a changed picture a new name.
 */
export const PHOTOS = {
  consultation: '50% 42%',
  reception: '60% 68%',
  doctor: '50% 18%',
  pharmacy: '70% 22%',
  laboratory: '45% 24%',
  scan: '50% 45%',
  ambulance: '50% 32%',
  'home-care': '50% 32%',
  telemedicine: '50% 26%',
  'check-up': '60% 34%',
  family: '50% 9%',
  phone: '50% 24%',
  call: '50% 34%',
  advice: '40% 24%',
} as const;

export type PhotoName = keyof typeof PHOTOS;
