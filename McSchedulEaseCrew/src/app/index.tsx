
import React, { useState } from 'react';

import { Brand } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';
import { showMessage } from '@/lib/dialogs';
import {
  View,
  Text,
  TextInput,
  TouchableOpacity,
  StyleSheet,
  Image,
  KeyboardAvoidingView,
  Platform,
  ScrollView,
  StatusBar,
  ActivityIndicator,
} from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { router } from 'expo-router';

const API_URL =
  'http://192.168.39.254/Softeng2-main/Softeng2-main/src/api/crew_login.php';

export default function LoginScreen() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [loading, setLoading] = useState(false);
  const { isDesktop, isPhone } = useResponsive();

  const handleLogin = async () => {
    if (!email.trim() || !password) {
      showMessage('Missing information', 'Enter your email and password to sign in.');
      return;
    }

    if (loading) return;

    setLoading(true);

    try {
      const response = await fetch(API_URL, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({
          email: email.trim(),
          password: password,
        }),
      });

      const data = await response.json();

      if (!response.ok || !data.success) {
        showMessage(
          'Sign-in failed',
          data.message || 'Check your email and password, then try again.'
        );
        return;
      }

      if (!data.token || !data.crew) {
        showMessage('Sign-in failed', 'The server sent an unexpected response.');
        return;
      }

      // Securely save the API token on the device
      await SecureStore.setItemAsync('crew_auth_token', data.token);

      // Save crew information for the app session
      await SecureStore.setItemAsync('crew_user', JSON.stringify(data.crew));

      router.replace('/dashboard');
    } catch (error) {
      console.error('Login API Error:', error);

      showMessage(
        'Cannot reach the server',
        'Check your internet connection and try again.'
      );
    } finally {
      setLoading(false);
    }
  };

  const form = (
    <View style={[styles.loginCard, isPhone && styles.loginCardPhone]}>
      <Text style={styles.welcome}>Welcome back</Text>
      <Text style={styles.subtitle}>Sign in with your crew account.</Text>

      <View style={styles.inputGroup}>
        <Text style={styles.label}>Email address</Text>
        <TextInput
          style={styles.input}
          placeholder="name@example.com"
          placeholderTextColor={Brand.faint}
          value={email}
          onChangeText={setEmail}
          autoCapitalize="none"
          autoCorrect={false}
          keyboardType="email-address"
          textContentType="emailAddress"
          autoComplete="email"
          editable={!loading}
          onSubmitEditing={handleLogin}
        />
      </View>

      <View style={styles.inputGroup}>
        <Text style={styles.label}>Password</Text>
        <View style={styles.passwordContainer}>
          <TextInput
            style={styles.passwordInput}
            placeholder="Your password"
            placeholderTextColor={Brand.faint}
            value={password}
            onChangeText={setPassword}
            secureTextEntry={!showPassword}
            autoCapitalize="none"
            textContentType="password"
            autoComplete="current-password"
            editable={!loading}
            onSubmitEditing={handleLogin}
          />
          <TouchableOpacity
            onPress={() => setShowPassword(!showPassword)}
            disabled={loading}
            accessibilityRole="button"
            accessibilityLabel={showPassword ? 'Hide password' : 'Show password'}
            style={styles.showPasswordButton}
          >
            <Text style={styles.showPassword}>{showPassword ? 'Hide' : 'Show'}</Text>
          </TouchableOpacity>
        </View>
      </View>

      <TouchableOpacity
        style={[styles.loginButton, loading && styles.loginButtonDisabled]}
        activeOpacity={0.85}
        onPress={handleLogin}
        disabled={loading}
        accessibilityRole="button"
      >
        {loading ? (
          <ActivityIndicator color="#FFFFFF" />
        ) : (
          <Text style={styles.loginButtonText}>Sign in</Text>
        )}
      </TouchableOpacity>

      <Text style={styles.footerNote}>
        For McSchedulEase crew only. Ask your manager if you cannot sign in.
      </Text>
    </View>
  );

  return (
    <View style={styles.root}>
      <StatusBar barStyle="light-content" />

      {/* Full-bleed background: an absolutely filled Image always covers the screen,
          unlike ImageBackground on web which stopped at the photo's own size. */}
      <Image
        source={require('../../assets/images/tabIcons/loginbg.jpg')}
        style={styles.backgroundImage}
        resizeMode="cover"
      />
      <View style={[styles.scrim, isDesktop && styles.scrimDesktop]} />

      <KeyboardAvoidingView
        style={styles.flex}
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}
      >
        <ScrollView
          contentContainerStyle={[
            styles.scrollContent,
            isPhone && styles.scrollContentPhone,
          ]}
          keyboardShouldPersistTaps="handled"
        >
          <View style={[styles.layout, isDesktop && styles.layoutDesktop]}>
            <View style={[styles.brandContainer, isDesktop && styles.brandContainerDesktop]}>
              <Image
                source={require('../../assets/images/logomcEase.jpg')}
                style={[styles.logo, isDesktop && styles.logoDesktop, isPhone && styles.logoPhone]}
                resizeMode="cover"
                accessibilityLabel="McSchedulEase logo"
              />

              <Text
                style={[
                  styles.brandName,
                  isDesktop && styles.brandNameDesktop,
                  isPhone && styles.brandNamePhone,
                ]}
              >
                McSchedulEase
              </Text>

              <Text style={[styles.tagline, isDesktop && styles.taglineDesktop]}>
                Your shifts, published and in one place.
              </Text>

              {isDesktop && (
                <View style={styles.points}>
                  {[
                    'See this week and the whole month at a glance',
                    'Check your station, shift time and break',
                    'Print or save your schedule as PDF or Excel',
                  ].map((point) => (
                    <View key={point} style={styles.point}>
                      <View style={styles.pointMark} />
                      <Text style={styles.pointText}>{point}</Text>
                    </View>
                  ))}
                </View>
              )}
            </View>

            {form}
          </View>

          <Text style={styles.copyright}>© 2026 McSchedulEase. All rights reserved.</Text>
        </ScrollView>
      </KeyboardAvoidingView>
    </View>
  );
}

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
  root: {
    flex: 1,
    backgroundColor: Brand.maroonDeep,
    overflow: 'hidden',
  },
  backgroundImage: {
    position: 'absolute',
    top: 0,
    left: 0,
    width: '100%',
    height: '100%',
  },
  scrim: {
    ...StyleSheet.absoluteFill,
    backgroundColor: 'rgba(62, 13, 24, 0.45)',
  },
  scrimDesktop: {
    backgroundColor: 'rgba(62, 13, 24, 0.55)',
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: 'center',
    paddingTop: 48,
    paddingBottom: 24,
    paddingHorizontal: 32,
  },
  scrollContentPhone: {
    paddingTop: 36,
    paddingHorizontal: 18,
  },
  layout: {
    flexGrow: 1,
    justifyContent: 'center',
    alignItems: 'center',
    width: '100%',
    maxWidth: 1120,
    alignSelf: 'center',
  },
  layoutDesktop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    gap: 64,
  },
  brandContainer: {
    alignItems: 'center',
    marginBottom: 28,
  },
  brandContainerDesktop: {
    flex: 1,
    alignItems: 'flex-start',
    marginBottom: 0,
    maxWidth: 560,
  },
  logo: {
    width: 96,
    height: 96,
    borderRadius: 24,
    marginBottom: 18,
    borderWidth: 3,
    borderColor: 'rgba(255,255,255,0.85)',
  },
  logoDesktop: {
    width: 112,
    height: 112,
    borderRadius: 28,
    marginBottom: 28,
  },
  logoPhone: {
    width: 80,
    height: 80,
    borderRadius: 20,
    marginBottom: 14,
  },
  brandName: {
    fontSize: 38,
    fontWeight: '900',
    color: '#FFFFFF',
    letterSpacing: -0.8,
    textShadowColor: 'rgba(0,0,0,0.35)',
    textShadowOffset: { width: 0, height: 2 },
    textShadowRadius: 12,
  },
  brandNameDesktop: {
    fontSize: 64,
    letterSpacing: -2,
    lineHeight: 68,
  },
  brandNamePhone: {
    fontSize: 32,
  },
  tagline: {
    color: Brand.butter,
    fontSize: 16,
    fontWeight: '600',
    marginTop: 8,
    textAlign: 'center',
  },
  taglineDesktop: {
    fontSize: 22,
    textAlign: 'left',
    marginTop: 14,
  },
  points: {
    marginTop: 36,
    gap: 14,
  },
  point: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 14,
  },
  pointMark: {
    width: 22,
    height: 6,
    borderRadius: 3,
    backgroundColor: Brand.mustard,
  },
  pointText: {
    color: 'rgba(255,255,255,0.92)',
    fontSize: 16,
  },
  loginCard: {
    width: '100%',
    maxWidth: 440,
    backgroundColor: 'rgba(255,255,255,0.97)',
    borderRadius: 22,
    padding: 32,
    borderTopWidth: 6,
    borderTopColor: Brand.mustard,
    elevation: 10,
    shadowColor: '#1A0509',
    shadowOffset: { width: 0, height: 18 },
    shadowOpacity: 0.35,
    shadowRadius: 40,
  },
  loginCardPhone: {
    padding: 22,
    borderRadius: 18,
  },
  welcome: {
    fontSize: 28,
    fontWeight: '900',
    color: Brand.maroon,
    letterSpacing: -0.5,
  },
  subtitle: {
    fontSize: 15,
    color: Brand.muted,
    marginTop: 4,
    marginBottom: 26,
  },
  inputGroup: {
    marginBottom: 18,
  },
  label: {
    color: Brand.ink,
    fontSize: 14,
    fontWeight: '700',
    marginBottom: 8,
  },
  input: {
    height: 50,
    borderWidth: 1.5,
    borderColor: Brand.lineStrong,
    borderRadius: 12,
    paddingHorizontal: 14,
    fontSize: 16,
    color: Brand.ink,
    backgroundColor: '#FFFFFF',
  },
  passwordContainer: {
    height: 50,
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1.5,
    borderColor: Brand.lineStrong,
    borderRadius: 12,
    paddingLeft: 14,
    backgroundColor: '#FFFFFF',
  },
  passwordInput: {
    flex: 1,
    minWidth: 0,
    height: '100%',
    fontSize: 16,
    color: Brand.ink,
  },
  showPasswordButton: {
    paddingHorizontal: 14,
    height: '100%',
    justifyContent: 'center',
  },
  showPassword: {
    color: Brand.maroon,
    fontSize: 14,
    fontWeight: '800',
  },
  loginButton: {
    height: 52,
    backgroundColor: Brand.maroon,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 10,
  },
  loginButtonDisabled: {
    opacity: 0.65,
  },
  loginButtonText: {
    color: '#FFFFFF',
    fontSize: 17,
    fontWeight: '800',
  },
  footerNote: {
    color: Brand.muted,
    fontSize: 13,
    lineHeight: 19,
    textAlign: 'center',
    marginTop: 18,
  },
  copyright: {
    color: 'rgba(255,244,199,0.8)',
    fontSize: 12,
    textAlign: 'center',
    marginTop: 32,
  },
});
