import { router } from 'expo-router';

import { API_ENDPOINTS } from '@/constants/api';
import * as SecureStore from '@/lib/secure-storage';

/** Thrown when the saved login is missing or no longer valid. */
export class SessionExpiredError extends Error {}

export async function clearSession() {
  await SecureStore.deleteItemAsync('crew_auth_token');
  await SecureStore.deleteItemAsync('crew_user');
}

/**
 * Calls crew_portal.php with the saved login token.
 * GET when no body is given, POST (JSON) otherwise.
 * On an expired login it clears the token and returns to the login screen.
 */
export async function crewApi<T = any>(
  action: string,
  body?: Record<string, unknown>
): Promise<T & { success: boolean; message?: string }> {
  const token = await SecureStore.getItemAsync('crew_auth_token');

  if (!token) {
    router.replace('/');
    throw new SessionExpiredError('Please log in again.');
  }

  const response = await fetch(
    `${API_ENDPOINTS.portal}?action=${encodeURIComponent(action)}`,
    {
      method: body ? 'POST' : 'GET',
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        ...(body ? { 'Content-Type': 'application/json' } : {}),
      },
      body: body ? JSON.stringify(body) : undefined,
    }
  );

  let data: any = null;
  try {
    data = await response.json();
  } catch {
    data = null;
  }

  if (response.status === 401) {
    await clearSession();
    router.replace('/');
    throw new SessionExpiredError(data?.message || 'Please log in again.');
  }

  if (!response.ok || !data || data.success === false) {
    throw new Error(data?.message || 'Something went wrong. Please try again.');
  }

  return data;
}

/** Signs out on the server (revokes the token) and on this device. */
export async function logoutCrew() {
  try {
    await crewApi('logout', {});
  } catch {
    // Still sign out locally if the server cannot be reached.
  }
  await clearSession();
  router.replace('/');
}
