import React, { useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  TextInputProps,
  View,
  ViewStyle,
} from 'react-native';

import { Brand } from '@/constants/brand';
import * as SecureStore from '@/lib/secure-storage';
import { confirmAction } from '@/lib/dialogs';
import { logoutCrew } from '@/lib/crew-api';

/* ------------------------------------------------------------------
   Session info for the page frame (name + role in the header)
------------------------------------------------------------------ */

export function useCrewUser() {
  const [user, setUser] = useState<{ name?: string; position?: string; email?: string }>({});

  useEffect(() => {
    SecureStore.getItemAsync('crew_user')
      .then((raw) => {
        if (raw) setUser(JSON.parse(raw));
      })
      .catch(() => undefined);
  }, []);

  const handleLogout = async () => {
    const ok = await confirmAction('Log out', 'Do you want to log out of McSchedulEase?', 'Log out');
    if (ok) await logoutCrew();
  };

  return { user, handleLogout };
}

/* ------------------------------------------------------------------
   Date helpers (local time, YYYY-MM-DD)
------------------------------------------------------------------ */

export const toKey = (d: Date) =>
  `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

export const fromKey = (key: string) => {
  const [y, m, d] = key.split('-').map(Number);
  return new Date(y, (m || 1) - 1, d || 1);
};

export const prettyDate = (key?: string | null, withYear = false) => {
  if (!key) return '';
  return fromKey(key.slice(0, 10)).toLocaleDateString('en-PH', {
    weekday: 'short',
    month: 'short',
    day: 'numeric',
    ...(withYear ? { year: 'numeric' } : {}),
  });
};

export const prettyDateTime = (value?: string | null) => {
  if (!value) return '';
  const [date, time = '00:00:00'] = value.split(' ');
  const [h, mi] = time.split(':').map(Number);
  const d = fromKey(date);
  d.setHours(h || 0, mi || 0);
  return d.toLocaleString('en-PH', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  });
};

export const prettyTime = (hhmm?: string | null) => {
  if (!hhmm) return '';
  const [h, m] = hhmm.split(':').map(Number);
  const suffix = h >= 12 ? 'PM' : 'AM';
  const hour = h % 12 === 0 ? 12 : h % 12;
  return `${hour}:${String(m).padStart(2, '0')} ${suffix}`;
};

/* ------------------------------------------------------------------
   Building blocks
------------------------------------------------------------------ */

export function Card({ children, style }: { children: React.ReactNode; style?: ViewStyle | ViewStyle[] }) {
  return <View style={[ui.card, style as any]}>{children}</View>;
}

export function CardHeader({ title, subtitle, right }: { title: string; subtitle?: string; right?: React.ReactNode }) {
  return (
    <View style={ui.cardHeader}>
      <View style={{ flex: 1 }}>
        <Text style={ui.cardTitle}>{title}</Text>
        {!!subtitle && <Text style={ui.cardSubtitle}>{subtitle}</Text>}
      </View>
      {right}
    </View>
  );
}

type ButtonProps = {
  label: string;
  onPress: () => void;
  variant?: 'primary' | 'outline' | 'ghost' | 'danger';
  disabled?: boolean;
  busy?: boolean;
  small?: boolean;
  testID?: string;
};

export function Button({ label, onPress, variant = 'primary', disabled, busy, small, testID }: ButtonProps) {
  const inactive = disabled || busy;
  return (
    <Pressable
      testID={testID}
      accessibilityRole="button"
      accessibilityState={{ disabled: !!inactive }}
      disabled={inactive}
      onPress={onPress}
      style={({ hovered, pressed }: any) => [
        ui.button,
        small && ui.buttonSmall,
        variant === 'primary' && ui.buttonPrimary,
        variant === 'outline' && ui.buttonOutline,
        variant === 'ghost' && ui.buttonGhost,
        variant === 'danger' && ui.buttonDanger,
        (hovered || pressed) && !inactive && { opacity: 0.85 },
        inactive && { opacity: 0.5 },
      ]}
    >
      {busy ? (
        <ActivityIndicator color={variant === 'primary' ? '#FFFFFF' : Brand.maroon} size="small" />
      ) : (
        <Text
          style={[
            ui.buttonText,
            small && ui.buttonTextSmall,
            variant === 'primary' ? { color: '#FFFFFF' } : null,
            variant === 'outline' || variant === 'ghost' ? { color: Brand.maroon } : null,
            variant === 'danger' ? { color: Brand.danger } : null,
          ]}
        >
          {label}
        </Text>
      )}
    </Pressable>
  );
}

export function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
  return (
    <View style={ui.field}>
      <Text style={ui.label}>{label}</Text>
      {children}
      {!!hint && <Text style={ui.hint}>{hint}</Text>}
    </View>
  );
}

export function Input(props: TextInputProps) {
  return (
    <TextInput
      placeholderTextColor={Brand.faint}
      {...props}
      style={[ui.input, props.multiline && ui.inputMultiline, props.style]}
    />
  );
}

export function Chips<T extends string>({
  options,
  value,
  onChange,
}: {
  options: { value: T; label: string }[];
  value: T;
  onChange: (value: T) => void;
}) {
  return (
    <View style={ui.chips}>
      {options.map((option) => {
        const active = option.value === value;
        return (
          <Pressable
            key={option.value}
            accessibilityRole="radio"
            accessibilityState={{ checked: active }}
            onPress={() => onChange(option.value)}
            style={[ui.chip, active && ui.chipActive]}
          >
            <Text style={[ui.chipText, active && ui.chipTextActive]}>{option.label}</Text>
          </Pressable>
        );
      })}
    </View>
  );
}

export function Banner({ kind, text, onClose }: { kind: 'success' | 'error' | 'info'; text: string; onClose?: () => void }) {
  if (!text) return null;
  const palette =
    kind === 'success'
      ? { bg: '#E8F5EC', fg: Brand.success }
      : kind === 'error'
      ? { bg: '#FCEBEA', fg: Brand.danger }
      : { bg: Brand.butter, fg: Brand.maroonDeep };
  return (
    <View style={[ui.banner, { backgroundColor: palette.bg }]} accessibilityRole="alert">
      <Text style={[ui.bannerText, { color: palette.fg }]}>{text}</Text>
      {onClose && (
        <Pressable onPress={onClose} accessibilityLabel="Dismiss">
          <Text style={[ui.bannerClose, { color: palette.fg }]}>×</Text>
        </Pressable>
      )}
    </View>
  );
}

const PILL_COLORS: Record<string, { bg: string; fg: string }> = {
  pending: { bg: '#FFF4D6', fg: '#8A6100' },
  approved: { bg: '#E3F3E8', fg: Brand.success },
  rejected: { bg: '#FCEBEA', fg: Brand.danger },
  replied: { bg: '#E3F3E8', fg: Brand.success },
  available: { bg: '#E3F3E8', fg: Brand.success },
  unavailable: { bg: '#FCEBEA', fg: Brand.danger },
  new: { bg: Brand.maroon, fg: '#FFFFFF' },
};

export function Pill({ label, tone }: { label: string; tone?: string }) {
  const c = PILL_COLORS[(tone || label).toLowerCase()] ?? { bg: '#F1ECE7', fg: Brand.muted };
  return (
    <View style={[ui.pill, { backgroundColor: c.bg }]}>
      <Text style={[ui.pillText, { color: c.fg }]}>{label}</Text>
    </View>
  );
}

export function Empty({ icon, title, text }: { icon: string; title: string; text?: string }) {
  return (
    <View style={ui.empty}>
      <Text style={ui.emptyIcon}>{icon}</Text>
      <Text style={ui.emptyTitle}>{title}</Text>
      {!!text && <Text style={ui.emptyText}>{text}</Text>}
    </View>
  );
}

export function Loading() {
  return (
    <View style={ui.loading}>
      <ActivityIndicator color={Brand.maroon} size="large" />
    </View>
  );
}

/* ------------------------------------------------------------------
   Date field: opens a small month calendar (works on web and phones)
------------------------------------------------------------------ */

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

export function DateField({
  value,
  onChange,
  min,
  placeholder = 'Choose a date',
  testID,
}: {
  value: string;
  onChange: (value: string) => void;
  min?: string;
  placeholder?: string;
  testID?: string;
}) {
  const [open, setOpen] = useState(false);
  const [month, setMonth] = useState(() => fromKey(value || min || toKey(new Date())));

  useEffect(() => {
    if (open) setMonth(fromKey(value || min || toKey(new Date())));
  }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  const days = useMemo(() => {
    const first = new Date(month.getFullYear(), month.getMonth(), 1);
    const start = new Date(first);
    start.setDate(1 - first.getDay());
    return Array.from({ length: 42 }, (_, i) => {
      const d = new Date(start);
      d.setDate(start.getDate() + i);
      return d;
    });
  }, [month]);

  const shiftMonth = (n: number) => setMonth(new Date(month.getFullYear(), month.getMonth() + n, 1));

  return (
    <>
      <Pressable
        testID={testID}
        accessibilityRole="button"
        onPress={() => setOpen(true)}
        style={[ui.input, ui.dateInput]}
      >
        <Text style={value ? ui.dateValue : ui.datePlaceholder}>
          {value ? prettyDate(value, true) : placeholder}
        </Text>
        <Text style={ui.dateIcon}>▦</Text>
      </Pressable>

      <Modal visible={open} transparent animationType="fade" onRequestClose={() => setOpen(false)}>
        <Pressable style={ui.modalBackdrop} onPress={() => setOpen(false)}>
          <Pressable style={ui.calendar} onPress={() => undefined}>
            <View style={ui.calendarHead}>
              <Pressable onPress={() => shiftMonth(-1)} style={ui.calendarNav} accessibilityLabel="Previous month">
                <Text style={ui.calendarNavText}>‹</Text>
              </Pressable>
              <Text style={ui.calendarTitle}>
                {month.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })}
              </Text>
              <Pressable onPress={() => shiftMonth(1)} style={ui.calendarNav} accessibilityLabel="Next month">
                <Text style={ui.calendarNavText}>›</Text>
              </Pressable>
            </View>
            <View style={ui.calendarGrid}>
              {WEEKDAYS.map((d) => (
                <Text key={d} style={ui.calendarWeekday}>
                  {d}
                </Text>
              ))}
              {days.map((d) => {
                const key = toKey(d);
                const disabled = !!min && key < min;
                const inMonth = d.getMonth() === month.getMonth();
                const selected = key === value;
                return (
                  <Pressable
                    key={key}
                    disabled={disabled}
                    accessibilityLabel={prettyDate(key, true)}
                    onPress={() => {
                      onChange(key);
                      setOpen(false);
                    }}
                    style={[ui.calendarDay, selected && ui.calendarDaySelected]}
                  >
                    <Text
                      style={[
                        ui.calendarDayText,
                        !inMonth && { color: Brand.faint },
                        disabled && { color: '#D6CEC8', textDecorationLine: 'line-through' },
                        selected && { color: '#FFFFFF' },
                      ]}
                    >
                      {d.getDate()}
                    </Text>
                  </Pressable>
                );
              })}
            </View>
            <Button label="Close" variant="ghost" small onPress={() => setOpen(false)} />
          </Pressable>
        </Pressable>
      </Modal>
    </>
  );
}

export const ui = StyleSheet.create({
  card: {
    backgroundColor: Brand.surface,
    borderRadius: 18,
    borderWidth: 1,
    borderColor: Brand.line,
    padding: 20,
    marginBottom: 16,
  },
  cardHeader: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 12,
    marginBottom: 16,
  },
  cardTitle: { color: Brand.ink, fontSize: 17, fontWeight: '800' },
  cardSubtitle: { color: Brand.muted, fontSize: 13, marginTop: 3, lineHeight: 18 },
  button: {
    borderRadius: 10,
    paddingVertical: 12,
    paddingHorizontal: 18,
    alignItems: 'center',
    justifyContent: 'center',
    minHeight: 44,
  },
  buttonSmall: { paddingVertical: 7, paddingHorizontal: 12, minHeight: 34 },
  buttonPrimary: { backgroundColor: Brand.maroon },
  buttonOutline: { borderWidth: 1.5, borderColor: Brand.maroon },
  buttonGhost: { backgroundColor: 'transparent' },
  buttonDanger: { borderWidth: 1.5, borderColor: '#E8B4B0' },
  buttonText: { fontSize: 14, fontWeight: '800' },
  buttonTextSmall: { fontSize: 13 },
  field: { marginBottom: 16 },
  label: { color: Brand.ink, fontSize: 13, fontWeight: '700', marginBottom: 7 },
  hint: { color: Brand.muted, fontSize: 12, marginTop: 6 },
  input: {
    borderWidth: 1,
    borderColor: Brand.lineStrong,
    borderRadius: 10,
    paddingHorizontal: 14,
    paddingVertical: 11,
    fontSize: 15,
    color: Brand.ink,
    backgroundColor: '#FFFFFF',
  },
  inputMultiline: { minHeight: 96, textAlignVertical: 'top' },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: {
    borderWidth: 1,
    borderColor: Brand.lineStrong,
    borderRadius: 999,
    paddingVertical: 8,
    paddingHorizontal: 14,
    backgroundColor: '#FFFFFF',
  },
  chipActive: { backgroundColor: Brand.maroon, borderColor: Brand.maroon },
  chipText: { color: Brand.ink, fontSize: 13, fontWeight: '600' },
  chipTextActive: { color: '#FFFFFF' },
  banner: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    borderRadius: 12,
    paddingVertical: 12,
    paddingHorizontal: 14,
    marginBottom: 16,
  },
  bannerText: { flex: 1, fontSize: 14, fontWeight: '600', lineHeight: 19 },
  bannerClose: { fontSize: 20, fontWeight: '700', paddingHorizontal: 4 },
  pill: { borderRadius: 999, paddingVertical: 3, paddingHorizontal: 10, alignSelf: 'flex-start' },
  pillText: { fontSize: 12, fontWeight: '800' },
  empty: { alignItems: 'center', paddingVertical: 28, paddingHorizontal: 12 },
  emptyIcon: { fontSize: 30, color: Brand.faint, marginBottom: 8 },
  emptyTitle: { color: Brand.ink, fontSize: 15, fontWeight: '700' },
  emptyText: { color: Brand.muted, fontSize: 13, marginTop: 4, textAlign: 'center' },
  loading: { paddingVertical: 60, alignItems: 'center' },
  row: {
    paddingVertical: 14,
    borderTopWidth: 1,
    borderTopColor: Brand.line,
  },
  rowFirst: { borderTopWidth: 0, paddingTop: 0 },
  rowHead: { flexDirection: 'row', alignItems: 'center', gap: 10, flexWrap: 'wrap' },
  rowTitle: { color: Brand.ink, fontSize: 15, fontWeight: '700', flexShrink: 1 },
  rowMeta: { color: Brand.muted, fontSize: 13, marginTop: 4, lineHeight: 18 },
  rowBody: { color: Brand.ink, fontSize: 14, marginTop: 8, lineHeight: 20 },
  rowActions: { flexDirection: 'row', gap: 8, marginTop: 10, flexWrap: 'wrap' },
  twoCol: { flexDirection: 'row', gap: 16, alignItems: 'flex-start' },
  col: { flex: 1, minWidth: 0 },
  dateInput: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  dateValue: { color: Brand.ink, fontSize: 15 },
  datePlaceholder: { color: Brand.faint, fontSize: 15 },
  dateIcon: { color: Brand.maroon, fontSize: 16 },
  modalBackdrop: {
    flex: 1,
    backgroundColor: 'rgba(30, 12, 18, 0.45)',
    alignItems: 'center',
    justifyContent: 'center',
    padding: 16,
  },
  calendar: {
    backgroundColor: '#FFFFFF',
    borderRadius: 18,
    padding: 16,
    width: '100%',
    maxWidth: 360,
  },
  calendarHead: { flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  calendarTitle: { flex: 1, textAlign: 'center', color: Brand.ink, fontSize: 16, fontWeight: '800' },
  calendarNav: { width: 40, height: 40, borderRadius: 10, alignItems: 'center', justifyContent: 'center', backgroundColor: Brand.paper },
  calendarNavText: { color: Brand.maroon, fontSize: 22, fontWeight: '800' },
  calendarGrid: { flexDirection: 'row', flexWrap: 'wrap', marginBottom: 8 },
  calendarWeekday: { width: `${100 / 7}%`, textAlign: 'center', color: Brand.muted, fontSize: 11, fontWeight: '700', paddingVertical: 6 },
  calendarDay: { width: `${100 / 7}%`, aspectRatio: 1, alignItems: 'center', justifyContent: 'center', borderRadius: 999 },
  calendarDaySelected: { backgroundColor: Brand.maroon },
  calendarDayText: { color: Brand.ink, fontSize: 14, fontWeight: '600' },
});
