
import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  RefreshControl,
  SafeAreaView,
  ScrollView,
  StyleSheet,
  Text,
  TouchableOpacity,
  View,
} from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { router } from 'expo-router';
import { API_BASE_URL } from '@/constants/api';

const API_URL = `${API_BASE_URL}/crew_schedule.php`;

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

const MAROON = '#701C2C';
const YELLOW = '#F5C542';
const PALE_YELLOW = '#FFF4C7';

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

  const loadSchedule = useCallback(async () => {
    try {
      setError('');

      const token = await SecureStore.getItemAsync('crew_auth_token');

      if (!token) {
        router.replace('/');
        return;
      }

      const startDate = formatDate(visibleStart);
      const endDate = formatDate(visibleEnd);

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
  }, [visibleStart, visibleEnd]);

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

  const openScheduleDetails = (item: Schedule) => {
    Alert.alert(
      `${item.shift_type} Shift`,
      `Date: ${formatDisplayDate(item.shift_date)}\n\n` +
        `Time: ${formatTime(item.start_time)} - ${formatTime(item.end_time)}\n\n` +
        `Station: ${item.station_name || 'Team Leader Support / Not assigned'}\n\n` +
        `Break: ${item.break_minutes} minutes\n\n` +
        `Notes: ${item.schedule_notes || 'No additional notes.'}`
    );
  };

  const renderDay = (date: Date, compact = false) => {
    const dateString = formatDate(date);
    const hasSchedule = schedules.some(
      item => item.shift_date === dateString
    );
    const selected = selectedDate === dateString;
    const isToday = dateString === today;

    return (
      <TouchableOpacity
        key={dateString}
        style={[
          compact ? styles.monthDay : styles.weekDay,
          selected && styles.selectedDay,
          isToday && !selected && styles.todayDay,
        ]}
        onPress={() => setSelectedDate(dateString)}
      >
        {!compact && (
          <Text style={[
            styles.weekDayName,
            selected && styles.selectedText,
          ]}>
            {date.toLocaleDateString('en-US', { weekday: 'short' })}
          </Text>
        )}

        <Text style={[
          compact ? styles.monthDayNumber : styles.weekDayNumber,
          date.getMonth() !== anchorDate.getMonth() && compact
            ? styles.outsideMonth
            : null,
          selected && styles.selectedText,
        ]}>
          {date.getDate()}
        </Text>

        <View
          style={[
            styles.dayDot,
            hasSchedule && styles.scheduleDot,
            selected && styles.selectedDot,
          ]}
        />
      </TouchableOpacity>
    );
  };

  if (loading && !refreshing) {
    return (
      <SafeAreaView style={styles.centered}>
        <ActivityIndicator size="large" color={MAROON} />
        <Text style={styles.loadingText}>Loading your schedule...</Text>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.container}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl refreshing={refreshing} onRefresh={onRefresh} />
        }
      >
        <View style={styles.header}>
          <TouchableOpacity
            style={styles.backButton}
            onPress={() => router.replace('/dashboard')}
          >
            <Text style={styles.backText}>‹</Text>
          </TouchableOpacity>

          <View style={styles.headerTitle}>
            <Text style={styles.brand}>McSchedulEase</Text>
            <Text style={styles.subtitle}>CREW WORKSPACE</Text>
          </View>

          <View style={styles.headerIcon}>
            <Text style={styles.headerIconText}>▦</Text>
          </View>
        </View>

        <View style={styles.headingSection}>
          <Text style={styles.greeting}>
            {crewName ? `Hello, ${crewName}!` : 'Hello, Crew!'}
          </Text>
          <Text style={styles.pageTitle}>My Schedule</Text>
          <Text style={styles.description}>
            View your published crew schedule.
          </Text>
        </View>

        <View style={styles.statsRow}>
          <View style={styles.statCard}>
            <Text style={styles.statIcon}>◷</Text>
            <Text style={styles.statValue}>{weeklyHours.toFixed(1)}</Text>
            <Text style={styles.statLabel}>Scheduled this week (hrs)</Text>
          </View>

          <View style={styles.statCard}>
            <Text style={styles.statIcon}>▦</Text>
            <Text style={styles.statValue}>{shiftCount}</Text>
            <Text style={styles.statLabel}>Assigned shifts this week</Text>
          </View>
        </View>

        <View style={styles.calendarCard}>
          <View style={styles.viewToggle}>
            <TouchableOpacity
              style={[
                styles.toggleButton,
                calendarView === 'week' && styles.activeToggle,
              ]}
              onPress={() => changeView('week')}
            >
              <Text style={[
                styles.toggleText,
                calendarView === 'week' && styles.activeToggleText,
              ]}>
                Weekly
              </Text>
            </TouchableOpacity>

            <TouchableOpacity
              style={[
                styles.toggleButton,
                calendarView === 'month' && styles.activeToggle,
              ]}
              onPress={() => changeView('month')}
            >
              <Text style={[
                styles.toggleText,
                calendarView === 'month' && styles.activeToggleText,
              ]}>
                Monthly
              </Text>
            </TouchableOpacity>
          </View>

          <View style={styles.calendarHeader}>
            <TouchableOpacity
              style={styles.arrowButton}
              onPress={() => changePeriod(-1)}
            >
              <Text style={styles.arrowText}>‹</Text>
            </TouchableOpacity>

            <Text style={styles.calendarTitle}>
              {calendarView === 'month'
                ? anchorDate.toLocaleDateString('en-PH', {
                    month: 'long',
                    year: 'numeric',
                  })
                : `${weekStart.toLocaleDateString('en-PH', {
                    month: 'short',
                    day: 'numeric',
                  })} – ${weekEnd.toLocaleDateString('en-PH', {
                    month: 'short',
                    day: 'numeric',
                    year: 'numeric',
                  })}`}
            </Text>

            <TouchableOpacity
              style={styles.arrowButton}
              onPress={() => changePeriod(1)}
            >
              <Text style={styles.arrowText}>›</Text>
            </TouchableOpacity>
          </View>

          <View style={styles.calendarGrid}>
            {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(day => (
              <View key={day} style={styles.weekdayHeading}>
                <Text style={styles.weekdayText}>{day}</Text>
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
            <View style={styles.legendDot} />
            <Text style={styles.legendText}>Published shift</Text>
            <View style={styles.todayLegendDot} />
            <Text style={styles.legendText}>Today</Text>
          </View>
        </View>

        <View style={styles.scheduleSection}>
          <Text style={styles.sectionTitle}>Schedule for</Text>
          <Text style={styles.selectedDate}>
            {formatDisplayDate(selectedDate)}
          </Text>

          {error ? (
            <View style={styles.errorCard}>
              <Text style={styles.errorTitle}>Unable to load schedule</Text>
              <Text style={styles.errorText}>{error}</Text>
              <TouchableOpacity
                style={styles.retryButton}
                onPress={() => {
                  setLoading(true);
                  loadSchedule();
                }}
              >
                <Text style={styles.retryText}>Try Again</Text>
              </TouchableOpacity>
            </View>
          ) : selectedSchedules.length === 0 ? (
            <View style={styles.emptyCard}>
              <Text style={styles.emptyIcon}>☀</Text>
              <Text style={styles.emptyTitle}>No Published Shift</Text>
              <Text style={styles.emptyText}>
                No published shift on this date. No assigned shift is shown as
                a rest / unassigned day.
              </Text>
            </View>
          ) : (
            selectedSchedules.map(item => (
              <TouchableOpacity
                key={item.id}
                style={styles.scheduleCard}
                onPress={() => openScheduleDetails(item)}
              >
                <View style={styles.scheduleTop}>
                  <View style={styles.shiftBadge}>
                    <Text style={styles.shiftBadgeText}>
                      {item.shift_type}
                    </Text>
                  </View>
                  <Text style={styles.publishedLabel}>Published</Text>
                </View>

                <Text style={styles.scheduleTime}>
                  {formatTime(item.start_time)} – {formatTime(item.end_time)}
                </Text>

                <Text style={styles.stationName}>
                  {item.station_name || 'Team Leader Support / Not assigned'}
                </Text>

                <Text style={styles.detailsHint}>
                  Tap to view shift details →
                </Text>
              </TouchableOpacity>
            ))
          )}
        </View>

        <View style={styles.footer}>
          <Text style={styles.footerText}>
            McSchedulEase • Crew Portal
          </Text>
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#FFF9F5',
  },
  content: {
    padding: 20,
    paddingBottom: 35,
  },
  centered: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#FFF9F5',
  },
  loadingText: {
    marginTop: 12,
    color: MAROON,
    fontWeight: '600',
  },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 25,
  },
  backButton: {
    width: 42,
    height: 42,
    borderRadius: 12,
    backgroundColor: PALE_YELLOW,
    justifyContent: 'center',
    alignItems: 'center',
  },
  backText: {
    color: MAROON,
    fontSize: 32,
    lineHeight: 36,
  },
  headerTitle: {
    flex: 1,
    marginLeft: 12,
  },
  brand: {
    fontSize: 19,
    fontWeight: '900',
    color: MAROON,
  },
  subtitle: {
    fontSize: 9,
    color: '#8A777B',
    letterSpacing: 2,
    marginTop: 2,
  },
  headerIcon: {
    width: 42,
    height: 42,
    backgroundColor: MAROON,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  headerIconText: {
    fontSize: 22,
    color: YELLOW,
  },
  headingSection: {
    marginBottom: 20,
  },
  greeting: {
    fontSize: 14,
    color: '#8A777B',
  },
  pageTitle: {
    fontSize: 29,
    fontWeight: '900',
    color: MAROON,
    marginTop: 4,
  },
  description: {
    color: '#75696C',
    marginTop: 5,
    fontSize: 13,
  },
  statsRow: {
    flexDirection: 'row',
    gap: 12,
    marginBottom: 20,
  },
  statCard: {
    flex: 1,
    backgroundColor: '#FFFFFF',
    borderRadius: 16,
    padding: 15,
    borderWidth: 1,
    borderColor: '#F0E4E0',
  },
  statIcon: {
    color: MAROON,
    fontSize: 21,
  },
  statValue: {
    fontSize: 26,
    fontWeight: '900',
    color: MAROON,
    marginTop: 8,
  },
  statLabel: {
    color: '#75696C',
    fontSize: 10,
    marginTop: 3,
  },
  calendarCard: {
    backgroundColor: '#FFFFFF',
    borderRadius: 18,
    padding: 15,
    borderWidth: 1,
    borderColor: '#F0E4E0',
    marginBottom: 25,
  },
  viewToggle: {
    flexDirection: 'row',
    backgroundColor: '#F7EFEB',
    borderRadius: 10,
    padding: 4,
    marginBottom: 18,
  },
  toggleButton: {
    flex: 1,
    paddingVertical: 10,
    alignItems: 'center',
    borderRadius: 8,
  },
  activeToggle: {
    backgroundColor: MAROON,
  },
  toggleText: {
    color: '#75696C',
    fontWeight: '700',
    fontSize: 13,
  },
  activeToggleText: {
    color: '#FFFFFF',
  },
  calendarHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: 18,
  },
  calendarTitle: {
    color: MAROON,
    fontSize: 17,
    fontWeight: '900',
  },
  arrowButton: {
    width: 34,
    height: 34,
    borderRadius: 10,
    backgroundColor: PALE_YELLOW,
    alignItems: 'center',
    justifyContent: 'center',
  },
  arrowText: {
    fontSize: 25,
    color: MAROON,
    lineHeight: 29,
  },
  calendarGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
  },
  weekdayHeading: {
    width: '14.2857%',
    alignItems: 'center',
    paddingVertical: 9,
  },
  weekdayText: {
    color: '#817477',
    fontSize: 11,
    fontWeight: '700',
  },
  monthDay: {
    width: '14.2857%',
    height: 52,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 9,
    marginVertical: 2,
  },
  monthDayNumber: {
    color: '#30262A',
    fontSize: 14,
    fontWeight: '700',
  },
  outsideMonth: {
    color: '#C8BFC0',
  },
  weekDay: {
    width: '14.2857%',
    height: 75,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 10,
  },
  weekDayName: {
    fontSize: 10,
    color: '#817477',
    fontWeight: '600',
    marginBottom: 8,
  },
  weekDayNumber: {
    fontSize: 16,
    color: '#30262A',
    fontWeight: '800',
  },
  selectedDay: {
    backgroundColor: MAROON,
  },
  todayDay: {
    borderWidth: 1,
    borderColor: MAROON,
  },
  selectedText: {
    color: '#FFFFFF',
  },
  dayDot: {
    width: 5,
    height: 5,
    borderRadius: 3,
    backgroundColor: 'transparent',
    marginTop: 6,
  },
  scheduleDot: {
    backgroundColor: YELLOW,
  },
  selectedDot: {
    backgroundColor: YELLOW,
  },
  legend: {
    flexDirection: 'row',
    alignItems: 'center',
    marginTop: 15,
    gap: 7,
  },
  legendDot: {
    width: 7,
    height: 7,
    borderRadius: 4,
    backgroundColor: YELLOW,
  },
  todayLegendDot: {
    width: 7,
    height: 7,
    borderRadius: 4,
    backgroundColor: MAROON,
    marginLeft: 12,
  },
  legendText: {
    fontSize: 10,
    color: '#817477',
  },
  scheduleSection: {
    marginBottom: 15,
  },
  sectionTitle: {
    fontSize: 18,
    fontWeight: '900',
    color: MAROON,
  },
  selectedDate: {
    color: '#817477',
    fontSize: 12,
    marginTop: 5,
    marginBottom: 14,
  },
  emptyCard: {
    backgroundColor: '#FFFFFF',
    borderRadius: 16,
    padding: 25,
    alignItems: 'center',
    borderWidth: 1,
    borderColor: '#F0E4E0',
  },
  emptyIcon: {
    fontSize: 32,
    color: YELLOW,
  },
  emptyTitle: {
    color: MAROON,
    fontSize: 16,
    fontWeight: '800',
    marginTop: 10,
  },
  emptyText: {
    color: '#817477',
    fontSize: 12,
    textAlign: 'center',
    marginTop: 6,
    lineHeight: 19,
  },
  scheduleCard: {
    backgroundColor: '#FFFFFF',
    borderRadius: 16,
    padding: 17,
    marginBottom: 12,
    borderLeftWidth: 5,
    borderLeftColor: YELLOW,
    borderWidth: 1,
    borderColor: '#F0E4E0',
  },
  scheduleTop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  shiftBadge: {
    backgroundColor: PALE_YELLOW,
    paddingHorizontal: 11,
    paddingVertical: 6,
    borderRadius: 8,
  },
  shiftBadgeText: {
    color: MAROON,
    fontSize: 11,
    fontWeight: '800',
  },
  publishedLabel: {
    color: '#398052',
    fontSize: 10,
    fontWeight: '700',
  },
  scheduleTime: {
    color: MAROON,
    fontSize: 20,
    fontWeight: '900',
    marginTop: 15,
  },
  stationName: {
    color: '#75696C',
    fontSize: 13,
    marginTop: 6,
  },
  detailsHint: {
    color: '#A08B8F',
    fontSize: 10,
    marginTop: 13,
  },
  errorCard: {
    backgroundColor: '#FFFFFF',
    borderWidth: 1,
    borderColor: '#E8B7B7',
    borderRadius: 16,
    padding: 20,
  },
  errorTitle: {
    fontSize: 16,
    fontWeight: '800',
    color: MAROON,
  },
  errorText: {
    color: '#75696C',
    fontSize: 12,
    marginTop: 7,
  },
  retryButton: {
    backgroundColor: MAROON,
    borderRadius: 10,
    padding: 12,
    alignItems: 'center',
    marginTop: 15,
  },
  retryText: {
    color: '#FFFFFF',
    fontWeight: '800',
  },
  footer: {
    alignItems: 'center',
    paddingVertical: 20,
  },
  footerText: {
    color: '#A08B8F',
    fontSize: 11,
  },
});