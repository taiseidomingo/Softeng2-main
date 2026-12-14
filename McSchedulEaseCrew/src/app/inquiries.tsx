import React, { useCallback, useEffect, useState } from 'react';
import { Text, View } from 'react-native';

import CrewShell from '@/components/CrewShell';
import {
  Banner,
  Button,
  Card,
  CardHeader,
  Empty,
  Field,
  Input,
  Loading,
  Pill,
  prettyDate,
  prettyDateTime,
  ui,
  useCrewUser,
} from '@/components/crew-ui';
import { Brand } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';
import { crewApi, SessionExpiredError } from '@/lib/crew-api';

type Inquiry = {
  id: number;
  message: string;
  date: string;
  status: string;
  admin_reply: string | null;
  responded_at: string | null;
};

export default function InquiriesScreen() {
  const { user, handleLogout } = useCrewUser();
  const { isDesktop } = useResponsive();

  const [items, setItems] = useState<Inquiry[]>([]);
  const [phone, setPhone] = useState('');
  const [message, setMessage] = useState('');
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    try {
      const data = await crewApi<{ inquiries: Inquiry[]; contact: string | null }>('inquiries');
      setItems(data.inquiries);
      setPhone((p) => p || data.contact || '');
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

  const send = async () => {
    if (!message.trim()) return setError('Please write your question or concern.');
    try {
      setSending(true);
      setError('');
      const result = await crewApi('inquiry_create', { phone, message });
      setNotice(result.message || 'Sent.');
      setMessage('');
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setSending(false);
    }
  };

  const formCard = (
    <Card>
      <CardHeader
        title="Send a message"
        subtitle="Questions about a shift, swaps, pay or anything else. Your manager replies here and you get a notification."
      />
      <Field label="Your message">
        <Input
          testID="inquiry-message"
          value={message}
          onChangeText={setMessage}
          placeholder="e.g. Can I swap my Saturday closing shift?"
          multiline
          maxLength={5000}
        />
      </Field>
      <Field label="Contact number" hint="So your manager can call or text you back.">
        <Input value={phone} onChangeText={setPhone} keyboardType="phone-pad" placeholder="09XX XXX XXXX" />
      </Field>
      <Button testID="inquiry-send" label="Send to manager" onPress={send} busy={sending} />
    </Card>
  );

  const listCard = (
    <Card>
      <CardHeader title="My messages" />
      {!items.length ? (
        <Empty icon="?" title="No messages yet" text="Messages you send and your manager’s replies show here." />
      ) : (
        items.map((item, i) => {
          const replied = !!item.admin_reply;
          return (
            <View key={item.id} style={[ui.row, i === 0 && ui.rowFirst]}>
              <View style={ui.rowHead}>
                <Text style={ui.rowTitle}>Sent {prettyDate(item.date, true)}</Text>
                <Pill label={replied ? 'Replied' : 'Waiting for reply'} tone={replied ? 'replied' : 'pending'} />
              </View>
              <Text style={ui.rowBody}>{item.message}</Text>
              {replied && (
                <View
                  style={{
                    marginTop: 10,
                    backgroundColor: Brand.paper,
                    borderLeftWidth: 3,
                    borderLeftColor: Brand.mustard,
                    borderRadius: 8,
                    padding: 12,
                  }}
                >
                  <Text style={[ui.rowMeta, { marginTop: 0, fontWeight: '700' }]}>
                    Manager replied {item.responded_at ? prettyDateTime(item.responded_at) : ''}
                  </Text>
                  <Text style={ui.rowBody}>{item.admin_reply}</Text>
                </View>
              )}
            </View>
          );
        })
      )}
    </Card>
  );

  return (
    <CrewShell
      title="Ask my manager"
      subtitle="Send a question or concern"
      crewName={user.name}
      crewRole={user.position}
      onLogout={handleLogout}
      refreshing={refreshing}
      onRefresh={() => {
        setRefreshing(true);
        load();
      }}
    >
      <Banner kind="success" text={notice} onClose={() => setNotice('')} />
      <Banner kind="error" text={error} onClose={() => setError('')} />
      {loading ? (
        <Loading />
      ) : isDesktop ? (
        <View style={ui.twoCol}>
          <View style={ui.col}>{formCard}</View>
          <View style={ui.col}>{listCard}</View>
        </View>
      ) : (
        <>
          {formCard}
          {listCard}
        </>
      )}
    </CrewShell>
  );
}
