import React from 'react';
import { Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, usePathname } from 'expo-router';

import { Brand } from '@/constants/brand';

type Route =
  | '/dashboard'
  | '/schedule'
  | '/availability'
  | '/requests'
  | '/inquiries'
  | '/notifications'
  | '/profile';

type MenuItem = { label: string; icon: string; route?: Route };

const menuItems: MenuItem[] = [
  { label: 'Dashboard', icon: '⌂', route: '/dashboard' },
  { label: 'My Schedule', icon: '▦', route: '/schedule' },
  { label: 'Availability', icon: '◷', route: '/availability' },
  { label: 'Leave / day-off requests', icon: '✓', route: '/requests' },
  { label: 'Ask my manager', icon: '?', route: '/inquiries' },
  { label: 'Notifications', icon: '✉', route: '/notifications' },
  { label: 'Profile & password', icon: '☺', route: '/profile' },
];

type PanelProps = {
  onNavigate?: () => void;
  onClose?: () => void;
  onLogout: () => void;
  onComingSoon?: (section: string) => void;
};

/** The menu itself. Rendered inline on desktop and inside a drawer on smaller screens. */
export function SidebarPanel({ onNavigate, onClose, onLogout, onComingSoon }: PanelProps) {
  const pathname = usePathname();

  return (
    <View style={styles.panel}>
      <View style={styles.panelHeader}>
        <View style={styles.brandMark}>
          <Text style={styles.brandMarkText}>M</Text>
        </View>
        <View style={styles.brandText}>
          <Text style={styles.brand}>McSchedulEase</Text>
          <Text style={styles.subtitle}>Crew portal</Text>
        </View>
        {onClose && (
          <Pressable
            onPress={onClose}
            accessibilityRole="button"
            accessibilityLabel="Close menu"
            style={styles.closeButton}
          >
            <Text style={styles.closeText}>×</Text>
          </Pressable>
        )}
      </View>

      <ScrollView style={styles.menu} contentContainerStyle={styles.menuContent}>
        {menuItems.map((item) => {
          const active = !!item.route && pathname === item.route;
          return (
            <Pressable
              key={item.label}
              accessibilityRole="link"
              accessibilityState={{ selected: active }}
              style={({ hovered, pressed }: any) => [
                styles.menuItem,
                (hovered || pressed) && styles.menuItemHover,
                active && styles.menuItemActive,
              ]}
              onPress={() => {
                onNavigate?.();
                if (item.route) {
                  if (!active) router.replace(item.route);
                } else {
                  onComingSoon?.(item.label);
                }
              }}
            >
              <Text style={[styles.menuIcon, active && styles.menuIconActive]}>
                {item.icon}
              </Text>
              <Text style={[styles.menuLabel, active && styles.menuLabelActive]}>
                {item.label}
              </Text>
              {!item.route && <Text style={styles.soon}>Soon</Text>}
            </Pressable>
          );
        })}
      </ScrollView>

      <View style={styles.bottomSection}>
        <Pressable
          style={({ hovered }: any) => [styles.logoutButton, hovered && styles.menuItemHover]}
          onPress={onLogout}
          accessibilityRole="button"
        >
          <Text style={styles.logoutIcon}>↩</Text>
          <Text style={styles.logoutText}>Log out</Text>
        </Pressable>
      </View>
    </View>
  );
}

type Props = PanelProps & {
  visible: boolean;
  onClose: () => void;
};

/** Slide-in drawer used on phones and tablets. */
export default function CrewSidebar({ visible, onClose, onLogout, onComingSoon }: Props) {
  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <View style={styles.overlay}>
        <View style={styles.drawer}>
          <SidebarPanel
            onClose={onClose}
            onNavigate={onClose}
            onLogout={onLogout}
            onComingSoon={onComingSoon}
          />
        </View>
        <Pressable style={styles.backdrop} onPress={onClose} accessibilityLabel="Close menu" />
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  overlay: {
    flex: 1,
    flexDirection: 'row',
    backgroundColor: 'rgba(30, 8, 14, 0.5)',
  },
  backdrop: { flex: 1 },
  drawer: {
    width: '84%',
    maxWidth: 300,
    height: '100%',
  },
  panel: {
    flex: 1,
    backgroundColor: Brand.maroonDeep,
    paddingTop: 22,
  },
  panelHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 20,
    paddingBottom: 22,
    borderBottomWidth: 1,
    borderBottomColor: 'rgba(255,255,255,0.08)',
  },
  brandMark: {
    width: 38,
    height: 38,
    borderRadius: 10,
    backgroundColor: Brand.mustard,
    alignItems: 'center',
    justifyContent: 'center',
  },
  brandMarkText: {
    color: Brand.maroon,
    fontSize: 20,
    fontWeight: '900',
  },
  brandText: { flex: 1, marginLeft: 12 },
  brand: {
    color: '#FFFFFF',
    fontSize: 17,
    fontWeight: '800',
  },
  subtitle: {
    color: Brand.mustard,
    fontSize: 12,
    marginTop: 2,
  },
  closeButton: {
    width: 36,
    height: 36,
    borderRadius: 18,
    alignItems: 'center',
    justifyContent: 'center',
  },
  closeText: {
    color: '#FFFFFF',
    fontSize: 28,
    lineHeight: 30,
  },
  menu: { flex: 1 },
  menuContent: {
    paddingHorizontal: 12,
    paddingVertical: 16,
    gap: 2,
  },
  menuItem: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 11,
    paddingHorizontal: 12,
    borderRadius: 10,
  },
  menuItemHover: {
    backgroundColor: 'rgba(255,255,255,0.06)',
  },
  menuItemActive: {
    backgroundColor: Brand.mustard,
  },
  menuIcon: {
    color: 'rgba(255,255,255,0.7)',
    fontSize: 17,
    width: 30,
  },
  menuIconActive: { color: Brand.maroonDeep },
  menuLabel: {
    flex: 1,
    color: 'rgba(255,255,255,0.88)',
    fontSize: 15,
    fontWeight: '600',
  },
  menuLabelActive: {
    color: Brand.maroonDeep,
    fontWeight: '800',
  },
  soon: {
    color: 'rgba(255,255,255,0.45)',
    fontSize: 11,
    fontWeight: '600',
  },
  bottomSection: {
    borderTopWidth: 1,
    borderTopColor: 'rgba(255,255,255,0.08)',
    padding: 12,
  },
  logoutButton: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 11,
    paddingHorizontal: 12,
    borderRadius: 10,
  },
  logoutIcon: {
    color: '#FFB4AB',
    fontSize: 17,
    width: 30,
  },
  logoutText: {
    color: '#FFB4AB',
    fontWeight: '700',
    fontSize: 15,
  },
});
