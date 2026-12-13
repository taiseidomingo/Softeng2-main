/**
 * McSchedulEase brand tokens shared by every crew screen.
 * Keep colours here so the login, dashboard and schedule stay in step.
 */
export const Brand = {
  maroon: '#701C2C',
  maroonDeep: '#3E0D18',
  maroonSoft: '#8E2E40',
  mustard: '#F5C542',
  mustardDeep: '#C9951A',
  butter: '#FFF4C7',
  paper: '#FBF7F2',
  surface: '#FFFFFF',
  line: '#EDE2D8',
  lineStrong: '#DCCBBD',
  ink: '#2A2024',
  muted: '#6D6467',
  faint: '#A2959A',
  today: '#2F6FDB',
  success: '#2E7D4F',
  danger: '#B3261E',
} as const;

/** Colour pair for each shift type: strong (text/bar) and soft (fill). */
const SHIFT_COLORS: Record<string, { strong: string; soft: string }> = {
  morning: { strong: '#1F64B8', soft: '#E3EEFB' },
  mid: { strong: '#7444BF', soft: '#EFE7FB' },
  closing: { strong: '#0F7A6C', soft: '#DFF3EF' },
  graveyard: { strong: '#3F3380', soft: '#E6E3F5' },
  gy: { strong: '#3F3380', soft: '#E6E3F5' },
};

export function shiftColors(type?: string | null) {
  const key = (type || '').trim().toLowerCase();
  return SHIFT_COLORS[key] ?? { strong: Brand.maroon, soft: Brand.butter };
}

export const SHIFT_LEGEND = [
  { name: 'Morning', ...shiftColors('morning') },
  { name: 'Mid', ...shiftColors('mid') },
  { name: 'Closing', ...shiftColors('closing') },
  { name: 'Graveyard', ...shiftColors('graveyard') },
];
