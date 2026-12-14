import React, { useCallback, useEffect, useState } from 'react';
import { Text, View } from 'react-native';

import CrewShell from '@/components/CrewShell';
import {
  Banner,
  Button,
  Card,
  CardHeader,
  Field,
  Input,
  Loading,
  Pill,
  prettyDate,
  ui,
  useCrewUser,
} from '@/components/crew-ui';
import { Brand } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';
import { crewApi, SessionExpiredError } from '@/lib/crew-api';
import * as SecureStore from '@/lib/secure-storage';

type Profile = {
  id: number;
  name: string;
  email: string;
  contact: string | null;
  position: string;
  employment_type: string;
  work_status: string;
  member_since: string;
};

type Station = { id: number; station_name: string; department: string };

export default function ProfileScreen() {
  const { user, handleLogout } = useCrewUser();
  const { isDesktop } = useResponsive();

  const [profile, setProfile] = useState<Profile | null>(null);
  const [stations, setStations] = useState<Station[]>([]);
  const [contact, setContact] = useState('');
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [savingContact, setSavingContact] = useState(false);
  const [savingPassword, setSavingPassword] = useState(false);
  const [passwords, setPasswords] = useState({ current: '', next: '', confirm: '' });
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    try {
      const data = await crewApi<{ profile: Profile; stations: Station[] }>('profile');
      setProfile(data.profile);
      setStations(data.stations);
      setContact(data.profile.contact || '');
      await SecureStore.setItemAsync(
        'crew_user',
        JSON.stringify({ id: data.profile.id, name: data.profile.name, email: data.profile.email, position: data.profile.position })
      );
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

  const saveContact = async () => {
    try {
      setSavingContact(true);
      setError('');
      const result = await crewApi('profile_update', { contact });
      setNotice(result.message || 'Saved.');
      await load();
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setSavingContact(false);
    }
  };

  const changePassword = async () => {
    setError('');
    if (!passwords.current || !passwords.next) return setError('Fill in your current and new password.');
    if (passwords.next !== passwords.confirm) return setError('The new passwords do not match.');
    try {
      setSavingPassword(true);
      const result = await crewApi('password_change', {
        current_password: passwords.current,
        new_password: passwords.next,
      });
      setNotice(result.message || 'Password changed.');
      setPasswords({ current: '', next: '', confirm: '' });
    } catch (e) {
      if (!(e instanceof SessionExpiredError)) setError((e as Error).message);
    } finally {
      setSavingPassword(false);
    }
  };

  const details: [string, string][] = profile
    ? [
        ['Email', profile.email],
        ['Position', profile.position || 'Crew member'],
        ['Employment', profile.employment_type || '—'],
        ['Work status', profile.work_status || 'Active'],
        ['Member since', prettyDate(profile.member_since?.slice(0, 10), true)],
      ]
    : [];

  const infoCard = (
    <Card>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 14, marginBottom: 18 }}>
        <View
          style={{
            width: 56,
            height: 56,
            borderRadius: 28,
            backgroundColor: Brand.mustard,
            alignItems: 'center',
            justifyContent: 'center',
          }}
        >
          <Text style={{ color: Brand.maroon, fontSize: 22, fontWeight: '900' }}>
            {(profile?.name || 'C').charAt(0).toUpperCase()}
          </Text>
        </View>
        <View style={{ flex: 1 }}>
          <Text style={{ color: Brand.ink, fontSize: 20, fontWeight: '800' }}>{profile?.name}</Text>
          <Text style={ui.rowMeta}>{profile?.position}</Text>
        </View>
      </View>

      {details.map(([label, value], i) => (
        <View key={label} style={[ui.row, i === 0 && ui.rowFirst, { flexDirection: 'row', justifyContent: 'space-between', gap: 12 }]}>
          <Text style={[ui.rowMeta, { marginTop: 0 }]}>{label}</Text>
          <Text style={[ui.rowTitle, { fontSize: 14, textAlign: 'right' }]}>{value}</Text>
        </View>
      ))}

      <Text style={[ui.label, { marginTop: 18 }]}>Trained stations</Text>
      {stations.length ? (
        <View style={ui.chips}>
          {stations.map((s) => (
            <Pill key={s.id} label={`${s.station_name} · ${s.department}`} tone="station" />
          ))}
        </View>
      ) : (
        <Text style={ui.rowMeta}>No stations recorded yet. Ask your manager to add your training.</Text>
      )}
      <Text style={[ui.hint, { marginTop: 14 }]}>
        To change your name, email or position, ask your manager.
      </Text>
    </Card>
  );

  const editCard = (
    <>
      <Card>
        <CardHeader title="Contact number" subtitle="Your manager uses this to reach you about shifts." />
        <Field label="Mobile number">
          <Input testID="profile-contact" value={contact} onChangeText={setContact} keyboardType="phone-pad" placeholder="09XX XXX XXXX" />
        </Field>
        <Button label="Save number" variant="outline" onPress={saveContact} busy={savingContact} />
      </Card>

      <Card>
        <CardHeader title="Change password" subtitle="At least 8 characters, with a letter and a number. Other phones you’re signed in on will be signed out." />
        <Field label="Current password">
          <Input
            testID="pw-current"
            value={passwords.current}
            onChangeText={(t) => setPasswords((p) => ({ ...p, current: t }))}
            secureTextEntry
            autoComplete="current-password"
          />
        </Field>
        <Field label="New password">
          <Input
            testID="pw-new"
            value={passwords.next}
            onChangeText={(t) => setPasswords((p) => ({ ...p, next: t }))}
            secureTextEntry
            autoComplete="new-password"
          />
        </Field>
        <Field label="Confirm new password">
          <Input
            testID="pw-confirm"
            value={passwords.confirm}
            onChangeText={(t) => setPasswords((p) => ({ ...p, confirm: t }))}
            secureTextEntry
            autoComplete="new-password"
          />
        </Field>
        <Button testID="pw-save" label="Change password" onPress={changePassword} busy={savingPassword} />
      </Card>
    </>
  );

  return (
    <CrewShell
      title="Profile & password"
      subtitle="Your details and sign-in"
      crewName={profile?.name || user.name}
      crewRole={profile?.position || user.position}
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
          <View style={ui.col}>{infoCard}</View>
          <View style={ui.col}>{editCard}</View>
        </View>
      ) : (
        <>
          {infoCard}
          {editCard}
        </>
      )}
    </CrewShell>
  );
}
