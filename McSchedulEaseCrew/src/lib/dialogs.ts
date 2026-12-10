import { Alert, Platform } from 'react-native';

/**
 * React Native's Alert does nothing in the web build, so buttons such as
 * "Log out" silently failed on the Vercel site. These helpers use the
 * browser's own dialogs on web and the native Alert everywhere else.
 */
const isWeb = Platform.OS === 'web';

export function showMessage(title: string, message: string) {
  if (isWeb) {
    if (typeof window !== 'undefined') window.alert(`${title}\n\n${message}`);
    return;
  }
  Alert.alert(title, message);
}

export function confirmAction(
  title: string,
  message: string,
  confirmLabel = 'OK'
): Promise<boolean> {
  if (isWeb) {
    return Promise.resolve(
      typeof window !== 'undefined' ? window.confirm(`${title}\n\n${message}`) : false
    );
  }

  return new Promise((resolve) => {
    Alert.alert(title, message, [
      { text: 'Cancel', style: 'cancel', onPress: () => resolve(false) },
      { text: confirmLabel, style: 'destructive', onPress: () => resolve(true) },
    ]);
  });
}
