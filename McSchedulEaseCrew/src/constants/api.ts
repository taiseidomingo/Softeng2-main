import { Platform } from 'react-native';

/**
 * Where the PHP backend lives.
 *
 * - Web build on Vercel: the backend is on the same website, so a relative
 *   URL is used and no extra setup is needed.
 * - Phone (Expo Go / app build): uses the deployed Vercel backend.
 * - Local testing against XAMPP: set EXPO_PUBLIC_API_BASE_URL in a `.env`
 *   file, e.g. EXPO_PUBLIC_API_BASE_URL=http://192.168.1.10
 */
const DEPLOYED_BACKEND = 'https://mcschedulease.vercel.app';

const configuredBase = process.env.EXPO_PUBLIC_API_BASE_URL?.replace(/\/+$/, '');

const SERVER_BASE =
  configuredBase ?? (Platform.OS === 'web' ? '' : DEPLOYED_BACKEND);

export const API_BASE_URL = `${SERVER_BASE}/Softeng2-main/Softeng2-main/src/api`;

export const API_ENDPOINTS = {
  login: `${API_BASE_URL}/crew_login.php`,
  dashboard: `${API_BASE_URL}/crew_dashboard.php`,
  schedule: `${API_BASE_URL}/crew_schedule.php`,
  portal: `${API_BASE_URL}/crew_portal.php`,
};
