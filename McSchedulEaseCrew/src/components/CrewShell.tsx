import React, { useState } from 'react';
import {
  Pressable,
  RefreshControl,
  ScrollView,
  StatusBar,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import CrewSidebar, { SidebarPanel } from '@/components/CrewSidebar';
import { Brand } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';

type Props = {
  title: string;
  subtitle?: string;
  crewName?: string;
  crewRole?: string;
  onLogout: () => void;
  onComingSoon?: (section: string) => void;
  refreshing?: boolean;
  onRefresh?: () => void;
  children: React.ReactNode;
};

/**
 * Page frame for signed-in crew screens.
 * Desktop: fixed sidebar on the left, scrolling content on the right.
 * Phone/tablet: maroon top bar with a menu button that opens a drawer.
 */
export default function CrewShell({
  title,
  subtitle,
  crewName,
  crewRole = 'Crew member',
  onLogout,
  onComingSoon,
  refreshing = false,
  onRefresh,
  children,
}: Props) {
  const { isDesktop, isPhone } = useResponsive();
  const insets = useSafeAreaInsets();
  const [menuOpen, setMenuOpen] = useState(false);

  const name = crewName || 'Crew member';
  const initial = name.trim().charAt(0).toUpperCase() || 'C';

  const pagePadding = isDesktop ? 36 : isPhone ? 16 : 28;

  const scroll = (
    <ScrollView
      style={styles.scroll}
      contentContainerStyle={[
        styles.scrollContent,
        { paddingHorizontal: pagePadding, paddingBottom: pagePadding + insets.bottom },
      ]}
      refreshControl={
        onRefresh ? (
          <RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={Brand.maroon} />
        ) : undefined
      }
    >
      <View style={styles.inner}>
        <View style={[styles.pageHeading, isPhone && styles.pageHeadingPhone]}>
          <View style={styles.pageHeadingText}>
            <Text style={[styles.title, isPhone && styles.titlePhone]}>{title}</Text>
            {!!subtitle && <Text style={styles.subtitle}>{subtitle}</Text>}
          </View>
          {isDesktop && (
            <View style={styles.userChip}>
              <View style={styles.avatar}>
                <Text style={styles.avatarText}>{initial}</Text>
              </View>
              <View>
                <Text style={styles.userName}>{name}</Text>
                <Text style={styles.userRole}>{crewRole}</Text>
              </View>
            </View>
          )}
        </View>

        {children}

        <Text style={styles.footer}>© 2026 McSchedulEase crew portal</Text>
      </View>
    </ScrollView>
  );

  if (isDesktop) {
    return (
      <View style={styles.desktopRoot}>
        <StatusBar barStyle="light-content" />
        <View style={styles.desktopSidebar}>
          <SidebarPanel onLogout={onLogout} onComingSoon={onComingSoon} />
        </View>
        <View style={styles.desktopMain}>{scroll}</View>
      </View>
    );
  }

  return (
    <View style={styles.root}>
      <StatusBar barStyle="light-content" />
      <CrewSidebar
        visible={menuOpen}
        onClose={() => setMenuOpen(false)}
        onLogout={() => {
          setMenuOpen(false);
          onLogout();
        }}
        onComingSoon={onComingSoon}
      />

      <View style={[styles.topBar, { paddingTop: insets.top + 12, paddingHorizontal: pagePadding }]}>
        <Pressable
          style={styles.iconButton}
          onPress={() => setMenuOpen(true)}
          accessibilityRole="button"
          accessibilityLabel="Open menu"
        >
          <Text style={styles.iconButtonText}>☰</Text>
        </Pressable>
        <View style={styles.topBrand}>
          <Text style={styles.topBrandName}>McSchedulEase</Text>
          <Text style={styles.topBrandSub}>Crew portal</Text>
        </View>
        <View style={[styles.avatar, styles.avatarOnMaroon]}>
          <Text style={styles.avatarText}>{initial}</Text>
        </View>
      </View>

      {scroll}
    </View>
  );
}

const styles = StyleSheet.create({
  root: {
    flex: 1,
    backgroundColor: Brand.paper,
  },
  desktopRoot: {
    flex: 1,
    flexDirection: 'row',
    backgroundColor: Brand.paper,
  },
  desktopSidebar: {
    width: 264,
    height: '100%',
  },
  desktopMain: {
    flex: 1,
    minWidth: 0,
  },
  scroll: { flex: 1 },
  scrollContent: {
    flexGrow: 1,
    paddingTop: 28,
  },
  inner: {
    width: '100%',
    maxWidth: 1280,
    alignSelf: 'center',
    flexGrow: 1,
  },
  pageHeading: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: 24,
    gap: 16,
  },
  pageHeadingPhone: { marginBottom: 18 },
  pageHeadingText: { flexShrink: 1 },
  title: {
    color: Brand.ink,
    fontSize: 30,
    fontWeight: '800',
    letterSpacing: -0.5,
  },
  titlePhone: { fontSize: 24 },
  subtitle: {
    color: Brand.muted,
    fontSize: 15,
    marginTop: 4,
  },
  userChip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    backgroundColor: Brand.surface,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: 999,
    paddingVertical: 6,
    paddingLeft: 6,
    paddingRight: 18,
  },
  avatar: {
    width: 38,
    height: 38,
    borderRadius: 19,
    backgroundColor: Brand.mustard,
    alignItems: 'center',
    justifyContent: 'center',
  },
  avatarOnMaroon: {
    borderWidth: 2,
    borderColor: 'rgba(255,255,255,0.25)',
  },
  avatarText: {
    color: Brand.maroon,
    fontSize: 16,
    fontWeight: '900',
  },
  userName: {
    color: Brand.ink,
    fontSize: 14,
    fontWeight: '700',
  },
  userRole: {
    color: Brand.muted,
    fontSize: 12,
    marginTop: 1,
  },
  topBar: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: Brand.maroon,
    paddingBottom: 14,
  },
  iconButton: {
    width: 42,
    height: 42,
    borderRadius: 10,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'rgba(255,255,255,0.1)',
  },
  iconButtonText: {
    color: '#FFFFFF',
    fontSize: 20,
  },
  topBrand: {
    flex: 1,
    marginLeft: 12,
  },
  topBrandName: {
    color: Brand.mustard,
    fontSize: 18,
    fontWeight: '900',
  },
  topBrandSub: {
    color: 'rgba(255,255,255,0.75)',
    fontSize: 12,
    marginTop: 1,
  },
  footer: {
    color: Brand.faint,
    fontSize: 12,
    textAlign: 'center',
    marginTop: 'auto',
    paddingTop: 32,
  },
});
