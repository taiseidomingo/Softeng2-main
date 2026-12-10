
import React, { useEffect, useState } from 'react';
import {
  View,
  Text,
  StyleSheet,
  ScrollView,
  ActivityIndicator,
} from 'react-native';
import * as SecureStore from '@/lib/secure-storage';
import { router } from 'expo-router';

type CrewUser = {
  id: number;
  name: string;
  email: string;
  position: string;
};

export default function DashboardScreen() {
  const [crew, setCrew] = useState<CrewUser | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const loadCrew = async () => {
      try {
        const token = await SecureStore.getItemAsync('crew_auth_token');
        const userData = await SecureStore.getItemAsync('crew_user');

        if (!token || !userData) {
          router.replace('/');
          return;
        }

        setCrew(JSON.parse(userData));
      } catch (error) {
        console.error('Session Error:', error);
        router.replace('/');
      } finally {
        setLoading(false);
      }
    };

    loadCrew();
  }, []);

  if (loading) {
    return (
      <View style={styles.loading}>
        <ActivityIndicator size="large" color="#701C2C" />
        <Text style={styles.loadingText}>Loading dashboard...</Text>
      </View>
    );
  }

  if (!crew) return null;

  return (
    <ScrollView style={styles.container}>
      <View style={styles.header}>
        <Text style={styles.brand}>McSchedulEase</Text>
        <Text style={styles.greeting}>Welcome back,</Text>
        <Text style={styles.name}>{crew.name}!</Text>
        <Text style={styles.position}>{crew.position}</Text>
      </View>

      <View style={styles.content}>
        <Text style={styles.sectionTitle}>My Dashboard</Text>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>My Schedule</Text>
          <Text style={styles.cardDescription}>
            Your weekly work schedule will appear here.
          </Text>
        </View>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>Availability</Text>
          <Text style={styles.cardDescription}>
            Manage your available days and preferred shifts.
          </Text>
        </View>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>Notifications</Text>
          <Text style={styles.cardDescription}>
            Stay updated with your schedule announcements.
          </Text>
        </View>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>My Profile</Text>
          <Text style={styles.cardDescription}>
            {crew.email}
          </Text>
        </View>
      </View>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#FFF8F0',
  },
  loading: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#FFF8F0',
  },
  loadingText: {
    marginTop: 12,
    color: '#701C2C',
  },
  header: {
    backgroundColor: '#701C2C',
    paddingTop: 65,
    paddingBottom: 35,
    paddingHorizontal: 25,
    borderBottomLeftRadius: 28,
    borderBottomRightRadius: 28,
  },
  brand: {
    color: '#F5C542',
    fontSize: 17,
    fontWeight: '900',
    marginBottom: 30,
  },
  greeting: {
    color: '#FFF4C7',
    fontSize: 16,
  },
  name: {
    color: '#FFFFFF',
    fontSize: 27,
    fontWeight: '900',
    marginTop: 5,
  },
  position: {
    color: '#F5C542',
    marginTop: 8,
    fontSize: 13,
    fontWeight: '600',
  },
  content: {
    padding: 22,
  },
  sectionTitle: {
    fontSize: 22,
    fontWeight: '900',
    color: '#30262A',
    marginBottom: 18,
  },
  card: {
    backgroundColor: '#FFFFFF',
    borderRadius: 16,
    padding: 20,
    marginBottom: 14,
    borderLeftWidth: 5,
    borderLeftColor: '#F5C542',
    elevation: 2,
  },
  cardTitle: {
    fontSize: 16,
    fontWeight: '800',
    color: '#701C2C',
  },
  cardDescription: {
    color: '#6D6467',
    fontSize: 13,
    marginTop: 8,
    lineHeight: 20,
  },
});
