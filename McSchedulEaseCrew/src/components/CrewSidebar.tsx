
import React from 'react';
import {
  View,
  Text,
  StyleSheet,
  Modal,
  Pressable,
  ScrollView,
} from 'react-native';
import { router } from 'expo-router';

type Props = {
  visible: boolean;
  onClose: () => void;
  onLogout: () => void;
};

const menuItems = [
  { label: 'Dashboard', icon: '⌂', route: '/dashboard' as const },
  { label: 'My Schedule', icon: '▦', route: '/schedule' as const },
  { label: 'Availability', icon: '◷' },
  { label: 'Notifications', icon: '♧' },
  { label: 'Leave / Day-Off Requests', icon: '✓' },
  { label: 'My Profile', icon: '♙' },
  { label: 'Settings', icon: '⚙' },
];

export default function CrewSidebar({
  visible,
  onClose,
  onLogout,
}: Props) {
  const navigateTo = (route: '/dashboard' | '/schedule') => {
    onClose();
    router.push(route);
  };

  return (
    <Modal
      visible={visible}
      transparent
      animationType="fade"
      onRequestClose={onClose}
    >
      <View style={styles.overlay}>
        <Pressable style={styles.backdrop} onPress={onClose} />

        <View style={styles.sidebar}>
          <View style={styles.sidebarHeader}>
            <View>
              <Text style={styles.brand}>McSchedulEase</Text>
              <Text style={styles.subtitle}>CREW PORTAL</Text>
            </View>

            <Pressable onPress={onClose}>
              <Text style={styles.closeButton}>×</Text>
            </Pressable>
          </View>

          <ScrollView style={styles.menu}>
            <Text style={styles.menuHeading}>MAIN MENU</Text>

            {menuItems.map((item) => (
              <Pressable
                key={item.label}
                style={styles.menuItem}
                onPress={() => {
                  if (item.route) {
                    navigateTo(item.route);
                  } else {
                    onClose();
                  }
                }}
              >
                <Text style={styles.menuIcon}>{item.icon}</Text>
                <Text style={styles.menuLabel}>{item.label}</Text>
              </Pressable>
            ))}
          </ScrollView>

          <View style={styles.bottomSection}>
            <Pressable
              style={styles.logoutButton}
              onPress={onLogout}
            >
              <Text style={styles.logoutIcon}>↪</Text>
              <Text style={styles.logoutText}>Logout</Text>
            </Pressable>

            <Text style={styles.version}>
              McSchedulEase • Crew Portal
            </Text>
          </View>
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  overlay: {
    flex: 1,
    flexDirection: 'row',
    backgroundColor: 'rgba(0,0,0,0.45)',
  },
  backdrop: {
    flex: 1,
  },
  sidebar: {
    width: '82%',
    maxWidth: 330,
    backgroundColor: '#FFF8F0',
    height: '100%',
    paddingTop: 55,
    paddingHorizontal: 20,
    elevation: 12,
  },
  sidebarHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    backgroundColor: '#701C2C',
    marginHorizontal: -20,
    marginTop: -55,
    paddingHorizontal: 22,
    paddingTop: 65,
    paddingBottom: 25,
  },
  brand: {
    color: '#FFFFFF',
    fontSize: 21,
    fontWeight: '900',
  },
  subtitle: {
    color: '#F5C542',
    fontSize: 10,
    fontWeight: '800',
    letterSpacing: 2,
    marginTop: 5,
  },
  closeButton: {
    color: '#FFFFFF',
    fontSize: 32,
    fontWeight: '300',
  },
  menu: {
    flex: 1,
    marginTop: 25,
  },
  menuHeading: {
    color: '#9A8E90',
    fontSize: 11,
    fontWeight: '800',
    letterSpacing: 1.5,
    marginBottom: 15,
  },
  menuItem: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 15,
    paddingHorizontal: 13,
    borderRadius: 12,
    marginBottom: 7,
  },
  menuIcon: {
    color: '#701C2C',
    fontSize: 21,
    width: 35,
    fontWeight: 'bold',
  },
  menuLabel: {
    color: '#30262A',
    fontSize: 14,
    fontWeight: '600',
    flex: 1,
  },
  bottomSection: {
    borderTopWidth: 1,
    borderTopColor: '#E9DCD2',
    paddingTop: 15,
    paddingBottom: 20,
  },
  logoutButton: {
    flexDirection: 'row',
    alignItems: 'center',
    padding: 12,
  },
  logoutIcon: {
    color: '#B3261E',
    fontSize: 22,
    marginRight: 15,
  },
  logoutText: {
    color: '#B3261E',
    fontWeight: '800',
    fontSize: 14,
  },
  version: {
    color: '#9A8E90',
    fontSize: 10,
    textAlign: 'center',
    marginTop: 15,
  },
});
