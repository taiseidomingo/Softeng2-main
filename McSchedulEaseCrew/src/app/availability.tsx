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
  prettyTime,
  toKey,
  ui,
  useCrewUser,
} from '@/components/crew-ui';
import { useResponsive } from '@/hooks/use-responsive';
import { crewApi, SessionExpiredError } from '@/lib/crew-api';
import { confirmAction } from '@/lib/dialogs';

type Entry = {
  id: number;
  available_date: string;
  is_available: boolean;
  preferred_shift: string;
  station_id: number | null;
  station_name: string | null;
  available_start_time: string | null;
  available_end_time: string | null;
  notes: string | null;
};

type Preset = { start: string; end: string; label: string };

type Data = {
  today: string;
  entries: Entry[];
  stations: { id: number; station_name: string; department: string }[];
  shifts: string[];
  presets: Record<string, Preset[]>;
};

const emptyForm = {
  available_date: '',
  is_available: '1',
  preferred_shift: 'Any',
  station_id: '',
  time: '',
  notes: '',
};

export default function AvailabilityScreen() {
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
      setError('');
      setData(await crewApi<Data>('availability'));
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

  const editEntry = (entry: Entry) => {
    set({
      available_date: entry.available_date,
      is_available: entry.is_available ? '1' : '0',
      preferred_shift: entry.preferred_shift || 'Any',
      station_id: entry.station_id ? String(entry.station_id) : '',
      time:
        entry.available_start_time && entry.available_end_time
          ? `${entry.available_start_time}|${entry.available_end_time}`
          : '',
      notes: entry.notes || '',
    });
    setNotice('');
    setError('');
  };

  const pickDate = (date: string) => {
    const existing = data?.entries.find((e) => e.available_date === date);
    if (existing) editEntry(existing);
    else set({ available_date: date });
  };

  const save = async () => {
    if (!form.available_date) {
      setError('Please choose a date.');
      return;
    }
    const [start = '', end = ''] = form.time ? form.time.split('|') : [];
    try {
      setSaving(true);
      setError('');
      const result = await crewApi('availability_save', {
        available_date: form.available_date,
        is_available: form.is_available,
        preferred_shift: form.is_available === '1' ? form.preferred_shift : 'Any',
        station_id: form.station_id,
        available_start_time: start,
        available_end_time: end,
        notes: form.notes,
      });
      setNotice(result.message || 'Saved.');
      setForm(emptyForm);
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setSaving(false);
    }
  };

  const remove = async (entry: Entry) => {
    const ok = await confirmAction(
      'Remove availability',
      `Remove your availability for ${prettyDate(entry.available_date, true)}?`,
      'Remove'
    );
    if (!ok) return;
    try {
      const result = await crewApi('availability_delete', { id: entry.id });
      setNotice(result.message || 'Removed.');
      if (form.available_date === entry.available_date) setForm(emptyForm);
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    }
  };

  const presets = form.preferred_shift !== 'Any' ? data?.presets?.[form.preferred_shift] ?? [] : [];
  const editing = !!data?.entries.some((e) => e.available_date === form.available_date);

  const formCard = (
    <Card>
      <CardHeader
        title={editing ? 'Update availability' : 'Add availability'}
        subtitle="Tell your manager when you can work. Your manager still decides the final schedule."
      />

      <Field label="Date">
        <DateField testID="availability-date" value={form.available_date} min={today} onChange={pickDate} />
      </Field>

      <Field label="Can you work this day?">
        <Chips
          value={form.is_available}
          onChange={(v) => set({ is_available: v })}
          options={[
            { value: '1', label: 'Available' },
            { value: '0', label: 'Not available' },
          ]}
        />
      </Field>

      {form.is_available === '1' && (
        <>
          <Field label="Preferred shift">
            <Chips
              value={form.preferred_shift}
              onChange={(v) => set({ preferred_shift: v, time: '' })}
              options={[
                { value: 'Any', label: 'Any shift' },
                ...(data?.shifts ?? ['Morning', 'Mid', 'Closing', 'Graveyard']).map((s) => ({ value: s, label: s })),
              ]}
            />
          </Field>

          {presets.length > 0 && (
            <Field label="Time" hint="Leave on “Whole shift” if any time in this shift is fine.">
              <Chips
                value={form.time}
                onChange={(v) => set({ time: v })}
                options={[
                  { value: '', label: 'Whole shift' },
                  ...presets.map((p) => ({ value: `${p.start}|${p.end}`, label: p.label })),
                ]}
              />
            </Field>
          )}

          {!!data?.stations.length && (
            <Field label="Preferred station">
              <Chips
                value={form.station_id}
                onChange={(v) => set({ station_id: v })}
                options={[
                  { value: '', label: 'Any I’m trained for' },
                  ...data.stations.map((s) => ({ value: String(s.id), label: s.station_name })),
                ]}
              />
            </Field>
          )}
        </>
      )}

      <Field label="Notes (optional)">
        <Input
          value={form.notes}
          onChangeText={(t) => set({ notes: t })}
          placeholder={form.is_available === '1' ? 'e.g. Can stay late if needed' : 'e.g. School exam'}
          multiline
          maxLength={500}
        />
      </Field>

      <View style={ui.rowActions}>
        <Button testID="availability-save" label={editing ? 'Update availability' : 'Save availability'} onPress={save} busy={saving} />
        {!!form.available_date && <Button label="Clear" variant="ghost" onPress={() => setForm(emptyForm)} />}
      </View>
    </Card>
  );

  const listCard = (
    <Card>
      <CardHeader title="Your upcoming availability" subtitle="Tap Edit to change a day." />
      {!data?.entries.length ? (
        <Empty icon="◷" title="Nothing submitted yet" text="Add the days you can or can’t work." />
      ) : (
        data.entries.map((entry, i) => (
          <View key={entry.id} style={[ui.row, i === 0 && ui.rowFirst]}>
            <View style={ui.rowHead}>
              <Text style={ui.rowTitle}>{prettyDate(entry.available_date, true)}</Text>
              <Pill label={entry.is_available ? 'Available' : 'Unavailable'} />
            </View>
            {entry.is_available && (
              <Text style={ui.rowMeta}>
                {entry.preferred_shift === 'Any' ? 'Any shift' : `${entry.preferred_shift} shift`}
                {entry.available_start_time && entry.available_end_time
                  ? ` · ${prettyTime(entry.available_start_time)} – ${prettyTime(entry.available_end_time)}`
                  : ''}
                {entry.station_name ? ` · ${entry.station_name}` : ''}
              </Text>
            )}
            {!!entry.notes && <Text style={ui.rowBody}>{entry.notes}</Text>}
            <View style={ui.rowActions}>
              <Button small variant="outline" label="Edit" onPress={() => editEntry(entry)} />
              <Button small variant="danger" label="Remove" onPress={() => remove(entry)} />
            </View>
          </View>
        ))
      )}
    </Card>
  );

  return (
    <CrewShell
      title="Availability"
      subtitle="Let your manager know when you can work"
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
