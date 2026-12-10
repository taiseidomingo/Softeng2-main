
import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { router } from 'expo-router';

const API_URL =
  'http://192.168.39.254/Softeng2-main/Softeng2-main/src/api/crew_schedule.php';

type CalendarView = 'month' | 'week';

type Schedule = {
  id: number;
  shift_date: string;
  start_time: string | null;
  end_time: string | null;
  break_minutes: number;
  shift_type: string;
  station_name: string | null;
  schedule_notes: string | null;
};

type ApiData = {
  success: boolean;
  message?: string;
  crew?: {
    id: number;
    name: string;
    email: string;
  };
  schedules?: Schedule[];
};

import CrewShell from '@/components/CrewShell';
import { Brand, shiftColors } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';
import { confirmAction, showMessage } from '@/lib/dialogs';

function formatDate(date: Date) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function parseDate(value: string) {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day, 12);
}

function getMonday(date: Date) {
  const result = new Date(date);
  const day = result.getDay();
  result.setDate(result.getDate() - (day === 0 ? 6 : day - 1));
  result.setHours(12, 0, 0, 0);
  return result;
}

function getMonthGrid(date: Date) {
  const firstDay = new Date(date.getFullYear(), date.getMonth(), 1, 12);
  const lastDay = new Date(date.getFullYear(), date.getMonth() + 1, 0, 12);

  const start = new Date(firstDay);
  start.setDate(start.getDate() - start.getDay());

  const end = new Date(lastDay);
  end.setDate(end.getDate() + (6 - end.getDay()));

  const dates: Date[] = [];
  const current = new Date(start);

  while (current <= end) {
    dates.push(new Date(current));
    current.setDate(current.getDate() + 1);
  }

  return dates;
}

function formatTime(time: string | null) {
  if (!time) return 'Not specified';

  const [hourText, minute] = time.split(':');
  const hour = Number(hourText);
  const suffix = hour >= 12 ? 'PM' : 'AM';

  return `${hour % 12 || 12}:${minute} ${suffix}`;
}

function formatDisplayDate(dateString: string) {
  return parseDate(dateString).toLocaleDateString('en-PH', {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  });
}

function getShiftHours(item: Schedule) {
  if (!item.start_time || !item.end_time) return 0;

  const start = new Date(`${item.shift_date}T${item.start_time}`);
  const end = new Date(`${item.shift_date}T${item.end_time}`);

  if (end <= start) {
    end.setDate(end.getDate() + 1);
  }

  const duration = (end.getTime() - start.getTime()) / 3600000;
  return Math.max(0, duration - Number(item.break_minutes || 0) / 60);
}

export default function ScheduleScreen() {
  const [calendarView, setCalendarView] = useState<CalendarView>('month');
  const [anchorDate, setAnchorDate] = useState(() => new Date());
  const [selectedDate, setSelectedDate] = useState(formatDate(new Date()));

  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [crewName, setCrewName] = useState('');

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState('');

  const today = formatDate(new Date());
  const { isDesktop, isPhone } = useResponsive();

  const monthDates = useMemo(
    () => getMonthGrid(anchorDate),
    [anchorDate]
  );

  const weekStart = getMonday(anchorDate);
  const weekEnd = new Date(weekStart);
  weekEnd.setDate(weekEnd.getDate() + 6);

  const visibleStart =
    calendarView === 'month'
      ? monthDates[0]
      : weekStart;

  const visibleEnd =
    calendarView === 'month'
      ? monthDates[monthDates.length - 1]
      : weekEnd;

  // Compare dates as strings so the effect below only re-runs when the
  // visible period really changes (Date objects are new on every render).
  const visibleStartKey = formatDate(visibleStart);
  const visibleEndKey = formatDate(visibleEnd);

  const loadSchedule = useCallback(async () => {
    try {
      setError('');

      const token = await SecureStore.getItemAsync('crew_auth_token');

      if (!token) {
        router.replace('/');
        return;
      }

      const startDate = visibleStartKey;
      const endDate = visibleEndKey;

      const response = await fetch(
        `${API_URL}?start_date=${startDate}&end_date=${endDate}`,
        {
          method: 'GET',
          headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
          },
        }
      );

      const data: ApiData = await response.json();

      if (response.status === 401) {
        await SecureStore.deleteItemAsync('crew_auth_token');
        await SecureStore.deleteItemAsync('crew_user');
        router.replace('/');
        return;
      }

      if (!response.ok || !data.success) {
        throw new Error(data.message || 'Unable to load your schedule.');
      }

      setSchedules(data.schedules || []);
      setCrewName(data.crew?.name || '');
    } catch (err) {
      setError(
        err instanceof Error ? err.message : 'Something went wrong.'
      );
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [visibleStartKey, visibleEndKey]);

  useEffect(() => {
    loadSchedule();
  }, [loadSchedule]);

  const selectedSchedules = schedules.filter(
    item => item.shift_date === selectedDate
  );

  // Weekly statistics are based on the week containing the selected date.
  const selectedWeekStart = getMonday(parseDate(selectedDate));
  const selectedWeekEnd = new Date(selectedWeekStart);
  selectedWeekEnd.setDate(selectedWeekEnd.getDate() + 6);

  const weeklySchedules = schedules.filter(item => {
    const date = parseDate(item.shift_date);
    return date >= selectedWeekStart && date <= selectedWeekEnd;
  });

  const weeklyHours = weeklySchedules.reduce(
    (total, item) => total + getShiftHours(item),
    0
  );

  const shiftCount = weeklySchedules.length;

  const onRefresh = () => {
    setRefreshing(true);
    loadSchedule();
  };

  const changePeriod = (direction: number) => {
    const next = new Date(anchorDate);

    if (calendarView === 'month') {
      next.setDate(1);
      next.setMonth(next.getMonth() + direction);
      setSelectedDate(formatDate(next));
    } else {
      next.setDate(next.getDate() + direction * 7);
      setSelectedDate(formatDate(getMonday(next)));
    }

    setAnchorDate(next);
    setLoading(true);
  };

  const changeView = (view: CalendarView) => {
    setCalendarView(view);
    setLoading(true);
  };

  const handleLogout = async () => {
    const confirmed = await confirmAction(
      'Log out',
      'Do you want to log out of McSchedulEase?',
      'Log out'
    );

    if (!confirmed) return;

    await SecureStore.deleteItemAsync('crew_auth_token');
    await SecureStore.deleteItemAsync('crew_user');
    router.replace('/');
  };

  const showComingSoon = (section: string) => {
    showMessage(section, 'This section is not available yet.');
  };

  const openScheduleDetails = (item: Schedule) => {
    showMessage(
      `${item.shift_type} shift`,
      `Date: ${formatDisplayDate(item.shift_date)}\n` +
        `Time: ${formatTime(item.start_time)} – ${formatTime(item.end_time)}\n` +
        `Station: ${item.station_name || 'Team leader support / not assigned'}\n` +
        `Break: ${item.break_minutes} minutes\n` +
        `Notes: ${item.schedule_notes || 'None'}`
    );
  };

  const renderDay = (date: Date, compact = false) => {
    const dateString = formatDate(date);
    const daySchedules = schedules.filter(item => item.shift_date === dateString);
    const selected = selectedDate === dateString;
    const isToday = dateString === today;
    const outside = compact && date.getMonth() !== anchorDate.getMonth();

    return (
      <Pressable
        key={dateString}
        style={({ hovered }: any) => [
          styles.dayCell,
          compact ? styles.monthDay : styles.weekDay,
          compact && isDesktop && styles.monthDayDesktop,
          hovered && !selected && styles.dayHover,
          isToday && !selected && styles.todayDay,
          selected && styles.selectedDay,
        ]}
        onPress={() => setSelectedDate(dateString)}
        accessibilityLabel={`${formatDisplayDate(dateString)}, ${daySchedules.length} shift${
          daySchedules.length === 1 ? '' : 's'
        }`}
      >
        {!compact && (
          <Text style={[styles.weekDayName, selected && styles.selectedText]}>
            {date.toLocaleDateString('en-US', { weekday: 'short' })}
          </Text>
        )}

        <Text
          style={[
            compact ? styles.monthDayNumber : styles.weekDayNumber,
            outside && styles.outsideMonth,
            selected && styles.selectedText,
          ]}
        >
          {date.getDate()}
        </Text>

        <View style={styles.dayMarks}>
          {daySchedules.slice(0, 3).map(item => (
            <View
              key={item.id}
              style={[
                styles.dayMark,
                { backgroundColor: selected ? Brand.mustard : shiftColors(item.shift_type).strong },
              ]}
            />
          ))}
        </View>

        {!isPhone && daySchedules.length > 0 && (
          <Text
            numberOfLines={1}
            style={[styles.dayShiftLabel, selected && styles.selectedSubText]}
          >
            {daySchedules[0].shift_type}
          </Text>
        )}
      </Pressable>
    );
  };

  if (loading && !refreshing && schedules.length === 0 && !crewName && !error) {
    return (
      <View style={styles.centered}>
        <ActivityIndicator size="large" color={Brand.maroon} />
        <Text style={styles.loadingText}>Loading your schedule…</Text>
      </View>
    );
  }

  const periodTitle =
    calendarView === 'month'
      ? anchorDate.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
      : `${weekStart.toLocaleDateString('en-PH', {
          month: 'short',
          day: 'numeric',
        })} – ${weekEnd.toLocaleDateString('en-PH', {
          month: 'short',
          day: 'numeric',
          year: 'numeric',
        })}`;

  const calendarCard = (
    <View style={styles.card}>
      <View style={styles.calendarToolbar}>
        <View style={styles.calendarHeader}>
          <Pressable
            style={styles.arrowButton}
            onPress={() => changePeriod(-1)}
            accessibilityLabel="Previous"
          >
            <Text style={styles.arrowText}>‹</Text>
          </Pressable>
          <Text style={[styles.calendarTitle, isPhone && styles.calendarTitlePhone]}>
            {periodTitle}
          </Text>
          <Pressable
            style={styles.arrowButton}
            onPress={() => changePeriod(1)}
            accessibilityLabel="Next"
          >
            <Text style={styles.arrowText}>›</Text>
          </Pressable>
          {loading && <ActivityIndicator size="small" color={Brand.maroon} />}
        </View>

        <View style={styles.viewToggle}>
          {(['week', 'month'] as CalendarView[]).map(view => {
            const active = calendarView === view;
            return (
              <Pressable
                key={view}
                style={[styles.toggleButton, active && styles.activeToggle]}
                onPress={() => changeView(view)}
                accessibilityRole="button"
                accessibilityState={{ selected: active }}
              >
                <Text style={[styles.toggleText, active && styles.activeToggleText]}>
                  {view === 'week' ? 'Week' : 'Month'}
                </Text>
              </Pressable>
            );
          })}
        </View>
      </View>

      <View style={styles.calendarGrid}>
        {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(day => (
          <View key={day} style={styles.weekdayHeading}>
            <Text style={styles.weekdayText}>{isPhone ? day.charAt(0) : day}</Text>
          </View>
        ))}

        {calendarView === 'month'
          ? monthDates.map(date => renderDay(date, true))
          : Array.from({ length: 7 }, (_, index) => {
              const date = new Date(weekStart);
              date.setDate(date.getDate() + index);
              return renderDay(date, false);
            })}
      </View>

      <View style={styles.legend}>
        <View style={[styles.legendSwatch, { backgroundColor: Brand.maroon }]} />
        <Text style={styles.legendText}>Selected day</Text>
        <View style={[styles.legendSwatch, styles.legendToday]} />
        <Text style={styles.legendText}>Today</Text>
        <View style={[styles.legendBar, { backgroundColor: shiftColors('morning').strong }]} />
        <Text style={styles.legendText}>Published shift</Text>
      </View>
    </View>
  );

  const dayPanel = (
    <View style={styles.scheduleSection}>
      <Text style={styles.sectionTitle}>{formatDisplayDate(selectedDate)}</Text>
      <Text style={styles.selectedDate}>
        {selectedSchedules.length === 0
          ? 'No published shift'
          : `${selectedSchedules.length} published shift${selectedSchedules.length === 1 ? '' : 's'}`}
      </Text>

      {error ? (
        <View style={styles.errorCard}>
          <Text style={styles.errorTitle}>Your schedule did not load</Text>
          <Text style={styles.errorText}>{error}</Text>
          <Pressable
            style={styles.retryButton}
            onPress={() => {
              setLoading(true);
              loadSchedule();
            }}
          >
            <Text style={styles.retryText}>Try again</Text>
          </Pressable>
        </View>
      ) : selectedSchedules.length === 0 ? (
        <View style={styles.emptyCard}>
          <Text style={styles.emptyTitle}>Rest day</Text>
          <Text style={styles.emptyText}>
            Days without a published shift are rest or unassigned days. Pick another
            date in the calendar to see its shift.
          </Text>
        </View>
      ) : (
        selectedSchedules.map(item => {
          const colors = shiftColors(item.shift_type);
          return (
            <Pressable
              key={item.id}
              style={({ hovered }: any) => [
                styles.scheduleCard,
                { borderLeftColor: colors.strong },
                hovered && styles.scheduleCardHover,
              ]}
              onPress={() => openScheduleDetails(item)}
              accessibilityRole="button"
            >
              <View style={styles.scheduleTop}>
                <View style={[styles.shiftBadge, { backgroundColor: colors.soft }]}>
                  <Text style={[styles.shiftBadgeText, { color: colors.strong }]}>
                    {item.shift_type}
                  </Text>
                </View>
                <Text style={styles.publishedLabel}>Published</Text>
              </View>

              <Text style={styles.scheduleTime}>
                {formatTime(item.start_time)} – {formatTime(item.end_time)}
              </Text>

              <View style={styles.scheduleFacts}>
                <View style={styles.scheduleFact}>
                  <Text style={styles.factLabel}>Station</Text>
                  <Text style={styles.factValue}>
                    {item.station_name || 'Team leader support'}
                  </Text>
                </View>
                <View style={styles.scheduleFact}>
                  <Text style={styles.factLabel}>Break</Text>
                  <Text style={styles.factValue}>{item.break_minutes} min</Text>
                </View>
              </View>

              {!!item.schedule_notes && (
                <Text style={styles.notes}>{item.schedule_notes}</Text>
              )}
            </Pressable>
          );
        })
      )}
    </View>
  );

  return (
    <CrewShell
      title="My schedule"
      subtitle="Your published shifts. Select a day to see its details."
      crewName={crewName}
      onLogout={handleLogout}
      onComingSoon={showComingSoon}
      refreshing={refreshing}
      onRefresh={onRefresh}
    >
      <View style={[styles.statsRow, isPhone && styles.statsRowPhone]}>
        <View style={styles.statCard}>
          <Text style={[styles.statValue, isPhone && styles.statValuePhone]}>
            {weeklyHours.toFixed(1)}
            <Text style={styles.statUnit}> hrs</Text>
          </Text>
          <Text style={styles.statLabel}>Work hours in the selected week</Text>
        </View>
        <View style={styles.statCard}>
          <Text style={[styles.statValue, isPhone && styles.statValuePhone]}>
            {shiftCount}
            <Text style={styles.statUnit}> {shiftCount === 1 ? 'shift' : 'shifts'}</Text>
          </Text>
          <Text style={styles.statLabel}>Assigned in the selected week</Text>
        </View>
      </View>

      <View style={[styles.layout, isDesktop && styles.layoutDesktop]}>
        <View style={styles.calendarColumn}>{calendarCard}</View>
        <View style={[styles.detailColumn, isDesktop && styles.detailColumnDesktop]}>
          {dayPanel}
        </View>
      </View>
    </CrewShell>
  );
}

const styles = StyleSheet.create({
  centered: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: Brand.paper,
  },
  loadingText: {
    marginTop: 12,
    color: Brand.muted,
    fontSize: 15,
  },
  statsRow: {
    flexDirection: 'row',
    gap: 16,
    marginBottom: 24,
  },
  statsRowPhone: {
    gap: 12,
    marginBottom: 18,
  },
  statCard: {
    flex: 1,
    minWidth: 0,
    backgroundColor: Brand.surface,
    borderRadius: 18,
    padding: 18,
    borderWidth: 1,
    borderColor: Brand.line,
  },
  statValue: {
    fontSize: 32,
    fontWeight: '900',
    color: Brand.maroon,
    letterSpacing: -1,
  },
  statValuePhone: {
    fontSize: 24,
  },
  statUnit: {
    fontSize: 14,
    fontWeight: '700',
    color: Brand.maroonSoft,
    letterSpacing: 0,
  },
  statLabel: {
    color: Brand.muted,
    fontSize: 13,
    marginTop: 4,
  },
  layout: {
    gap: 24,
  },
  layoutDesktop: {
    flexDirection: 'row',
    alignItems: 'flex-start',
  },
  calendarColumn: {
    flex: 1,
    minWidth: 0,
  },
  detailColumn: {},
  detailColumnDesktop: {
    width: 380,
  },
  card: {
    backgroundColor: Brand.surface,
    borderRadius: 18,
    padding: 18,
    borderWidth: 1,
    borderColor: Brand.line,
  },
  calendarToolbar: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
    marginBottom: 14,
  },
  calendarHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
  },
  calendarTitle: {
    color: Brand.ink,
    fontSize: 18,
    fontWeight: '800',
    minWidth: 150,
    textAlign: 'center',
  },
  calendarTitlePhone: {
    fontSize: 16,
    minWidth: 0,
  },
  arrowButton: {
    width: 36,
    height: 36,
    borderRadius: 10,
    backgroundColor: Brand.butter,
    alignItems: 'center',
    justifyContent: 'center',
  },
  arrowText: {
    fontSize: 24,
    color: Brand.maroon,
    fontWeight: '800',
    lineHeight: 26,
  },
  viewToggle: {
    flexDirection: 'row',
    backgroundColor: '#F4ECE4',
    borderRadius: 10,
    padding: 3,
  },
  toggleButton: {
    paddingVertical: 7,
    paddingHorizontal: 16,
    borderRadius: 8,
  },
  activeToggle: {
    backgroundColor: Brand.maroon,
  },
  toggleText: {
    color: Brand.muted,
    fontWeight: '700',
    fontSize: 14,
  },
  activeToggleText: {
    color: '#FFFFFF',
  },
  calendarGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
  },
  weekdayHeading: {
    width: '14.2857%',
    alignItems: 'center',
    paddingVertical: 8,
  },
  weekdayText: {
    color: Brand.muted,
    fontSize: 13,
    fontWeight: '700',
  },
  dayCell: {
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 12,
    borderWidth: 2,
    borderColor: 'transparent',
  },
  monthDay: {
    width: '14.2857%',
    height: 58,
  },
  monthDayDesktop: {
    height: 86,
  },
  weekDay: {
    width: '14.2857%',
    height: 110,
  },
  dayHover: {
    backgroundColor: '#FFF8E6',
  },
  monthDayNumber: {
    color: Brand.ink,
    fontSize: 15,
    fontWeight: '700',
  },
  outsideMonth: {
    color: '#C8BFC0',
  },
  weekDayName: {
    fontSize: 12,
    color: Brand.muted,
    fontWeight: '600',
    marginBottom: 6,
  },
  weekDayNumber: {
    fontSize: 20,
    color: Brand.ink,
    fontWeight: '800',
  },
  selectedDay: {
    backgroundColor: Brand.maroon,
  },
  todayDay: {
    borderColor: Brand.today,
  },
  selectedText: {
    color: '#FFFFFF',
  },
  selectedSubText: {
    color: Brand.butter,
  },
  dayMarks: {
    flexDirection: 'row',
    gap: 3,
    height: 5,
    marginTop: 6,
  },
  dayMark: {
    width: 12,
    height: 5,
    borderRadius: 3,
  },
  dayShiftLabel: {
    color: Brand.muted,
    fontSize: 11,
    fontWeight: '600',
    marginTop: 5,
    paddingHorizontal: 2,
  },
  legend: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    alignItems: 'center',
    marginTop: 14,
    gap: 8,
  },
  legendSwatch: {
    width: 12,
    height: 12,
    borderRadius: 4,
  },
  legendToday: {
    borderWidth: 2,
    borderColor: Brand.today,
    marginLeft: 8,
  },
  legendBar: {
    width: 14,
    height: 5,
    borderRadius: 3,
    marginLeft: 8,
  },
  legendText: {
    fontSize: 13,
    color: Brand.muted,
  },
  scheduleSection: {},
  sectionTitle: {
    fontSize: 20,
    fontWeight: '800',
    color: Brand.ink,
  },
  selectedDate: {
    color: Brand.muted,
    fontSize: 14,
    marginTop: 3,
    marginBottom: 14,
  },
  emptyCard: {
    backgroundColor: Brand.surface,
    borderRadius: 18,
    padding: 22,
    borderWidth: 1,
    borderColor: Brand.line,
    borderStyle: 'dashed',
  },
  emptyTitle: {
    color: Brand.maroon,
    fontSize: 17,
    fontWeight: '800',
  },
  emptyText: {
    color: Brand.muted,
    fontSize: 14,
    marginTop: 6,
    lineHeight: 21,
  },
  scheduleCard: {
    backgroundColor: Brand.surface,
    borderRadius: 18,
    padding: 20,
    marginBottom: 12,
    borderLeftWidth: 6,
    borderWidth: 1,
    borderColor: Brand.line,
  },
  scheduleCardHover: {
    borderColor: Brand.lineStrong,
  },
  scheduleTop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  shiftBadge: {
    paddingHorizontal: 12,
    paddingVertical: 5,
    borderRadius: 999,
  },
  shiftBadgeText: {
    fontSize: 13,
    fontWeight: '800',
  },
  publishedLabel: {
    color: Brand.success,
    fontSize: 13,
    fontWeight: '700',
  },
  scheduleTime: {
    color: Brand.ink,
    fontSize: 24,
    fontWeight: '900',
    letterSpacing: -0.5,
    marginTop: 14,
  },
  scheduleFacts: {
    flexDirection: 'row',
    gap: 10,
    marginTop: 14,
  },
  scheduleFact: {
    flex: 1,
    backgroundColor: '#FAF6F1',
    borderRadius: 10,
    padding: 12,
  },
  factLabel: {
    color: Brand.muted,
    fontSize: 12,
  },
  factValue: {
    color: Brand.ink,
    fontSize: 14,
    fontWeight: '700',
    marginTop: 2,
  },
  notes: {
    color: Brand.muted,
    fontSize: 14,
    lineHeight: 20,
    marginTop: 12,
  },
  errorCard: {
    backgroundColor: Brand.surface,
    borderWidth: 1,
    borderColor: '#E8B7B7',
    borderRadius: 18,
    padding: 20,
  },
  errorTitle: {
    fontSize: 17,
    fontWeight: '800',
    color: Brand.danger,
  },
  errorText: {
    color: Brand.muted,
    fontSize: 14,
    marginTop: 6,
    lineHeight: 20,
  },
  retryButton: {
    backgroundColor: Brand.maroon,
    borderRadius: 10,
    padding: 12,
    alignItems: 'center',
    marginTop: 14,
  },
  retryText: {
    color: '#FFFFFF',
    fontWeight: '800',
    fontSize: 14,
  },
});
