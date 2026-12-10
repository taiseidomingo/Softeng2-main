
import React, { useState } from 'react';
import {
  View,
  Text,
  TextInput,
  TouchableOpacity,
  StyleSheet,
  Image,
  ImageBackground,
  KeyboardAvoidingView,
  Platform,
  ScrollView,
  StatusBar,
  ActivityIndicator,
  Alert,
} from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { router } from 'expo-router';
import { API_BASE_URL } from '@/constants/api';

const API_URL = `${API_BASE_URL}/crew_login.php`;

export default function LoginScreen() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [loading, setLoading] = useState(false);

  const handleLogin = async () => {
    if (!email.trim() || !password) {
      Alert.alert('Missing Information', 'Please enter your email and password.');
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
        Alert.alert(
          'Login Failed',
          data.message || 'Unable to sign in. Please try again.'
        );
        return;
      }

      if (!data.token || !data.crew) {
        Alert.alert('Login Error', 'Invalid server response.');
        return;
      }

      // Securely save the API token on the device
      await SecureStore.setItemAsync('crew_auth_token', data.token);

      // Save crew information for the app session
      await SecureStore.setItemAsync(
        'crew_user',
        JSON.stringify(data.crew)
      );

      Alert.alert(
  'Welcome!',
  `Login successful. Welcome, ${data.crew.name}!`,
  [
    {
      text: 'Continue',
      onPress: () => router.replace('/dashboard'),
    },
  ]
);

    } catch (error) {
      console.error('Login API Error:', error);

      Alert.alert(
        'Connection Error',
        'Unable to connect to the server. Check that your phone and computer are connected to the same Wi-Fi and Apache is running.'
      );
    } finally {
      setLoading(false);
    }
  };

  return (
    <ImageBackground
      source={require('../../assets/images/tabIcons/loginbg.jpg')}
      style={styles.background}
      resizeMode="cover"
    >
      <StatusBar barStyle="light-content" />

      <View style={styles.overlay}>
        <KeyboardAvoidingView
          style={styles.flex}
          behavior={Platform.OS === 'ios' ? 'padding' : undefined}
        >
          <ScrollView
            contentContainerStyle={styles.scrollContent}
            keyboardShouldPersistTaps="handled"
          >
            <View style={styles.container}>
              <View style={styles.brandContainer}>
                <Image
                  source={require('../../assets/images/logomcEase.jpg')}
                  style={styles.logo}
                  resizeMode="contain"
                />

                <Text style={styles.brandName}>McSchedulEase</Text>

                <Text style={styles.tagline}>
                  SMART CREW SCHEDULING SYSTEM
                </Text>
              </View>

              <View style={styles.loginCard}>
                <Text style={styles.welcome}>Welcome Back!</Text>

                <Text style={styles.subtitle}>
                  Sign in to access your crew account.
                </Text>

                <View style={styles.inputGroup}>
                  <Text style={styles.label}>Email Address</Text>

                  <TextInput
                    style={styles.input}
                    placeholder="Enter your registered email"
                    placeholderTextColor="#9A8F92"
                    value={email}
                    onChangeText={setEmail}
                    autoCapitalize="none"
                    autoCorrect={false}
                    keyboardType="email-address"
                    textContentType="emailAddress"
                    editable={!loading}
                  />
                </View>

                <View style={styles.inputGroup}>
                  <Text style={styles.label}>Password</Text>

                  <View style={styles.passwordContainer}>
                    <TextInput
                      style={styles.passwordInput}
                      placeholder="Enter your password"
                      placeholderTextColor="#9A8F92"
                      value={password}
                      onChangeText={setPassword}
                      secureTextEntry={!showPassword}
                      autoCapitalize="none"
                      textContentType="password"
                      editable={!loading}
                    />

                    <TouchableOpacity
                      onPress={() => setShowPassword(!showPassword)}
                      disabled={loading}
                    >
                      <Text style={styles.showPassword}>
                        {showPassword ? 'HIDE' : 'SHOW'}
                      </Text>
                    </TouchableOpacity>
                  </View>
                </View>

                <TouchableOpacity
                  style={[
                    styles.loginButton,
                    loading && styles.loginButtonDisabled,
                  ]}
                  activeOpacity={0.85}
                  onPress={handleLogin}
                  disabled={loading}
                >
                  {loading ? (
                    <ActivityIndicator color="#FFFFFF" />
                  ) : (
                    <Text style={styles.loginButtonText}>SIGN IN</Text>
                  )}
                </TouchableOpacity>

                <Text style={styles.footerNote}>
                  Authorized crew members only.
                </Text>
              </View>

              <Text style={styles.copyright}>
                © 2026 McSchedulEase. All rights reserved.
              </Text>
            </View>
          </ScrollView>
        </KeyboardAvoidingView>
      </View>
    </ImageBackground>
  );
}

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
  background: {
    flex: 1,
    backgroundColor: '#4D101D',
  },
  overlay: {
    flex: 1,
    backgroundColor: 'transparent',
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: 'center',
    paddingVertical: 35,
    paddingHorizontal: 22,
  },
  container: {
    width: '100%',
    maxWidth: 440,
    alignSelf: 'center',
    alignItems: 'center',
  },
  brandContainer: {
    alignItems: 'center',
    marginBottom: 27,
  },
  logo: {
    width: 125,
    height: 105,
    marginBottom: 8,
  },
  brandName: {
    fontSize: 29,
    fontWeight: '900',
    color: '#FFFFFF',
    letterSpacing: 0.5,
  },
  tagline: {
    color: '#FFF4C7',
    fontSize: 10,
    fontWeight: '700',
    letterSpacing: 2,
    marginTop: 7,
  },
  loginCard: {
    width: '100%',
    backgroundColor: 'rgba(255,255,255,0.94)',
    borderRadius: 24,
    padding: 25,
    borderWidth: 1,
    borderColor: 'rgba(255,255,255,0.7)',
    elevation: 10,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 5 },
    shadowOpacity: 0.2,
    shadowRadius: 12,
  },
  welcome: {
    fontSize: 26,
    fontWeight: '900',
    color: '#701C2C',
    marginBottom: 6,
  },
  subtitle: {
    fontSize: 13,
    color: '#6D6467',
    marginBottom: 26,
  },
  inputGroup: {
    marginBottom: 19,
  },
  label: {
    color: '#30262A',
    fontSize: 13,
    fontWeight: '700',
    marginBottom: 9,
  },
  input: {
    height: 52,
    borderWidth: 1,
    borderColor: 'rgba(112,28,44,0.20)',
    borderRadius: 12,
    paddingHorizontal: 15,
    fontSize: 14,
    color: '#30262A',
    backgroundColor: '#FFFFFF',
  },
  passwordContainer: {
    height: 52,
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
    borderColor: 'rgba(112,28,44,0.20)',
    borderRadius: 12,
    paddingHorizontal: 15,
    backgroundColor: '#FFFFFF',
  },
  passwordInput: {
    flex: 1,
    fontSize: 14,
    color: '#30262A',
  },
  showPassword: {
    color: '#701C2C',
    fontSize: 11,
    fontWeight: '900',
    paddingLeft: 10,
  },
  loginButton: {
    height: 54,
    backgroundColor: '#701C2C',
    borderRadius: 13,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 8,
    elevation: 4,
  },
  loginButtonDisabled: {
    opacity: 0.65,
  },
  loginButtonText: {
    color: '#FFFFFF',
    fontSize: 15,
    fontWeight: '900',
    letterSpacing: 2,
  },
  footerNote: {
    color: '#6D6467',
    fontSize: 11,
    textAlign: 'center',
    marginTop: 20,
  },
  copyright: {
    color: '#FFF4C7',
    fontSize: 10,
    textAlign: 'center',
    marginTop: 27,
  },
});
