import { useWindowDimensions } from 'react-native';

/**
 * Breakpoints for the crew app.
 * - phone:   < 700px  (single column, menu opens as a drawer)
 * - tablet:  700–1099 (two-column grids, drawer menu)
 * - desktop: ≥ 1100   (sidebar always visible, multi-column layout)
 */
export const BREAKPOINTS = { tablet: 700, desktop: 1100 } as const;

export function useResponsive() {
  const { width, height } = useWindowDimensions();

  const isDesktop = width >= BREAKPOINTS.desktop;
  const isTablet = !isDesktop && width >= BREAKPOINTS.tablet;
  const isPhone = width < BREAKPOINTS.tablet;

  return { width, height, isPhone, isTablet, isDesktop };
}
