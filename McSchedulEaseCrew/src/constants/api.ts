// Base URL of the PHP backend (folder that holds crew_login.php, etc.).
// Override at build time with EXPO_PUBLIC_API_BASE_URL, e.g. in a .env file
// or in the Vercel / EAS environment settings.
export const API_BASE_URL = (
  process.env.EXPO_PUBLIC_API_BASE_URL ??
  'http://192.168.39.254/Softeng2-main/Softeng2-main/src/api'
).replace(/\/+$/, '');

export const API_ENDPOINTS = {
  login: `${API_BASE_URL}/crew_login.php`,
  dashboard: `${API_BASE_URL}/crew_dashboard.php`,
  schedule: `${API_BASE_URL}/crew_schedule.php`,
};
