import React, { useCallback, useEffect, useState } from 'react';
import { Text, View } from 'react-native';

import CrewShell from '@/components/CrewShell';
import {
  Banner,
  Button,
  Card,
  CardHeader,
  Chips,
  DateField,
  Empty,
  Field,
  Input,
  Loading,
  Pill,
  prettyDate,
  prettyDateTime,
  toKey,
  ui,
  useCrewUser,
} from '@/components/crew-ui';
import { useResponsive } from '@/hooks/use-responsive';
import { crewApi, SessionExpiredError } from '@/lib/crew-api';
import { confirmAction } from '@/lib/dialogs';

type RequestRow = {
  id: number;
  request_type: string;
  start_date: string;
  end_date: string | null;
  reason: string | null;
  status: 'Pending' | 'Approved' | 'Rejected';
  manager_notes: string | null;
  created_at: string;
  reviewed_at: string | null;
};

type Data = {
  today: string;
  requests: RequestRow[];
  request_types: string[];
  reasons: string[];
};

const emptyForm = { request_type: 'Day Off', reason_category: '', start_date: '', end_date: '', details: '' };

export default function RequestsScreen() {
  const { user, handleLogout } = useCrewUser();
  const { isDesktop } = useResponsive();

  const [data, setData] = useState<Data | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState(emptyForm);

  const load = useCallback(async () => {
    try {
      setData(await crewApi<Data>('requests'));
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

  const today = data?.today || toKey(new Date());
  const set = (patch: Partial<typeof emptyForm>) => setForm((f) => ({ ...f, ...patch }));
  const isDayOff = form.request_type === 'Day Off';

  const submit = async () => {
    if (!form.start_date) return setError(isDayOff ? 'Please choose the day.' : 'Please choose the start date.');
    if (!form.reason_category) return setError('Please choose a reason.');
    try {
      setSaving(true);
      setError('');
      const result = await crewApi('request_create', {
        ...form,
        end_date: isDayOff ? form.start_date : form.end_date || form.start_date,
      });
      setNotice(result.message || 'Request sent.');
      setForm(emptyForm);
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setSaving(false);
    }
  };

  const cancel = async (row: RequestRow) => {
    const ok = await confirmAction('Cancel request', `Cancel your ${row.request_type} request for ${range(row)}?`, 'Cancel request');
    if (!ok) return;
    try {
      const result = await crewApi('request_cancel', { id: row.id });
      setNotice(result.message || 'Cancelled.');
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    }
  };

  const formCard = (
    <Card>
      <CardHeader title="New request" subtitle="Your manager will approve or reject it. You’ll get a notification." />

      <Field label="Type">
        <Chips
          value={form.request_type}
          onChange={(v) => set({ request_type: v, end_date: '' })}
          options={(data?.request_types ?? ['Leave', 'Day Off']).map((t) => ({
            value: t,
            label: t === 'Leave' ? 'Leave (one or more days)' : 'Day off (one day)',
          }))}
        />
      </Field>

      <View style={isDesktop ? ui.twoCol : undefined}>
        <View style={isDesktop ? ui.col : undefined}>
          <Field label={isDayOff ? 'Day' : 'From'}>
            <DateField
              testID="request-start"
              value={form.start_date}
              min={today}
              onChange={(v) => set({ start_date: v, end_date: form.end_date && form.end_date < v ? v : form.end_date })}
            />
          </Field>
        </View>
        {!isDayOff && (
          <View style={isDesktop ? ui.col : undefined}>
            <Field label="Until">
              <DateField
                testID="request-end"
                value={form.end_date}
                min={form.start_date || today}
                placeholder="Same day"
                onChange={(v) => set({ end_date: v })}
              />
            </Field>
          </View>
        )}
      </View>

      <Field label="Reason">
        <Chips
          value={form.reason_category}
          onChange={(v) => set({ reason_category: v })}
          options={(data?.reasons ?? []).map((r) => ({ value: r, label: r }))}
        />
      </Field>

      <Field label="Details (optional)">
        <Input
          value={form.details}
          onChangeText={(t) => set({ details: t })}
          placeholder="Anything your manager should know"
          multiline
          maxLength={2000}
        />
      </Field>

      <Button testID="request-submit" label="Send request" onPress={submit} busy={saving} />
    </Card>
  );

  const listCard = (
    <Card>
      <CardHeader title="My requests" />
      {!data?.requests.length ? (
        <Empty icon="✓" title="No requests yet" text="Requests you send will show here with their status." />
      ) : (
        data.requests.map((row, i) => (
          <View key={row.id} style={[ui.row, i === 0 && ui.rowFirst]}>
            <View style={ui.rowHead}>
              <Text style={ui.rowTitle}>
                {row.request_type} · {range(row)}
              </Text>
              <Pill label={row.status} />
            </View>
            <Text style={ui.rowMeta}>Sent {prettyDateTime(row.created_at)}</Text>
            {!!row.reason && <Text style={ui.rowBody}>{row.reason.replace(/^Reason: /, '').replace(/\nDetails: /, '\n')}</Text>}
            {!!row.manager_notes && (
              <Text style={[ui.rowBody, { fontStyle: 'italic' }]}>Manager: {row.manager_notes}</Text>
            )}
            {row.status === 'Pending' && (
              <View style={ui.rowActions}>
                <Button small variant="danger" label="Cancel request" onPress={() => cancel(row)} />
              </View>
            )}
          </View>
        ))
      )}
    </Card>
  );

  return (
    <CrewShell
      title="Leave & day-off requests"
      subtitle="Ask for time off and track your manager’s answer"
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

function range(row: RequestRow) {
  const end = row.end_date || row.start_date;
  return end === row.start_date
    ? prettyDate(row.start_date, true)
    : `${prettyDate(row.start_date)} – ${prettyDate(end, true)}`;
}
