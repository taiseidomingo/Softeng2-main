import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { router } from 'expo-router';

import CrewShell from '@/components/CrewShell';
import {
  Banner,
  Button,
  Card,
  CardHeader,
  Empty,
  Loading,
  Pill,
  prettyDateTime,
  ui,
  useCrewUser,
} from '@/components/crew-ui';
import { Brand } from '@/constants/brand';
import { crewApi, SessionExpiredError } from '@/lib/crew-api';

type Notification = {
  id: number;
  schedule_id: number | null;
  title: string;
  message: string;
  notification_type: string;
  is_read: boolean;
  created_at: string;
};

const ICONS: Record<string, string> = {
  schedule_published: '▦',
  request_approved: '✓',
  request_rejected: '✕',
  inquiry_reply: '?',
};

/** Where tapping a notification should take the crew member. */
function targetFor(n: Notification): '/schedule' | '/requests' | '/inquiries' | null {
  const type = n.notification_type.toLowerCase();
  if (type.includes('schedule')) return '/schedule';
  if (type.includes('request') || type.includes('leave')) return '/requests';
  if (type.includes('inquiry')) return '/inquiries';
  return null;
}

export default function NotificationsScreen() {
  const { user, handleLogout } = useCrewUser();

  const [items, setItems] = useState<Notification[]>([]);
  const [unread, setUnread] = useState(0);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      const data = await crewApi<{ unread: number; notifications: Notification[] }>('notifications');
      setItems(data.notifications);
      setUnread(data.unread);
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const markRead = async (n: Notification) => {
    if (n.is_read) return;
    setItems((list) => list.map((x) => (x.id === n.id ? { ...x, is_read: true } : x)));
    setUnread((u) => Math.max(0, u - 1));
    try {
      await crewApi('notification_read', { id: n.id });
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    }
  };

  const markAll = async () => {
    try {
      setBusy(true);
      await crewApi('notifications_read_all', {});
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <CrewShell
      title="Notifications"
      subtitle={unread ? `${unread} unread` : 'You’re all caught up'}
      crewName={user.name}
      crewRole={user.position}
      onLogout={handleLogout}
      refreshing={refreshing}
      onRefresh={() => {
        setRefreshing(true);
        load();
      }}
    >
      <Banner kind="error" text={error} onClose={() => setError('')} />
      {loading ? (
        <Loading />
      ) : (
        <Card>
          <CardHeader
            title="Schedule updates and replies"
            subtitle="New shifts, request decisions and answers from your manager."
            right={
              unread > 0 ? (
                <Button testID="mark-all-read" small variant="outline" label="Mark all as read" onPress={markAll} busy={busy} />
              ) : undefined
            }
          />
          {!items.length ? (
            <Empty icon="✉" title="No notifications yet" text="You’ll see new shifts and request decisions here." />
          ) : (
            items.map((n, i) => {
              const target = targetFor(n);
              return (
                <Pressable
                  key={n.id}
                  onPress={() => markRead(n)}
                  style={[ui.row, i === 0 && ui.rowFirst, { flexDirection: 'row', gap: 12 }]}
                >
                  <View
                    style={{
                      width: 38,
                      height: 38,
                      borderRadius: 19,
                      backgroundColor: n.is_read ? Brand.paper : Brand.butter,
                      alignItems: 'center',
                      justifyContent: 'center',
                    }}
                  >
                    <Text style={{ color: Brand.maroon, fontWeight: '800', fontSize: 16 }}>
                      {ICONS[n.notification_type] ?? '✉'}
                    </Text>
                  </View>
                  <View style={{ flex: 1 }}>
                    <View style={ui.rowHead}>
                      <Text style={[ui.rowTitle, !n.is_read && { color: Brand.maroon }]}>{n.title}</Text>
                      {!n.is_read && <Pill label="New" />}
                    </View>
                    <Text style={ui.rowMeta}>{prettyDateTime(n.created_at)}</Text>
                    <Text style={ui.rowBody}>{n.message}</Text>
                    <View style={ui.rowActions}>
                      {!n.is_read && <Button small variant="ghost" label="Mark as read" onPress={() => markRead(n)} />}
                      {target && (
                        <Button
                          small
                          variant="outline"
                          label={target === '/schedule' ? 'View schedule' : target === '/requests' ? 'View requests' : 'View messages'}
                          onPress={() => {
                            markRead(n);
                            router.push(target);
                          }}
                        />
                      )}
                    </View>
                  </View>
                </Pressable>
              );
            })
          )}
        </Card>
      )}
    </CrewShell>
  );
}
