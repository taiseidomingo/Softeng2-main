import React, { useCallback, useEffect, useMemo, useState } from 'react';

import {
  View,
  Text,
  StyleSheet,
  StatusBar,
  ScrollView,
  ActivityIndicator,
  RefreshControl,
  Pressable,
  Alert,
} from 'react-native';

import * as SecureStore from 'expo-secure-store';
import { router } from 'expo-router';

import * as Print from 'expo-print';
import * as Sharing from 'expo-sharing';
import * as FileSystem from 'expo-file-system/legacy';
import * as XLSX from 'xlsx';

import CrewSidebar from '../components/CrewSidebar';
import { API_BASE_URL } from '@/constants/api';

const API_URL = `${API_BASE_URL}/crew_dashboard.php`;

const MAROON = '#701C2C';
const DARK_MAROON = '#4D101D';
const YELLOW = '#F5C542';
const PALE_YELLOW = '#FFF4C7';
const BACKGROUND = '#FFF8F0';
const TEXT = '#30262A';
const MUTED = '#6D6467';

type CalendarView = 'month' | 'week';

type Crew = {
  id?: number;
  name?: string;
  email?: string;
  contact?: string;
  position?: string;
  work_status?: string;
};

type Schedule = {
  id: number;
  shift_date: string;
  start_time: string;
  end_time: string;
  break_minutes?: number;
  shift_type: string;
  station_name?: string | null;
  status?: string;
};

type DashboardData = {
  success?: boolean;
  crew?: Crew;
  statistics?: {
    weekly_hours?: number;
    weekly_shift_count?: number;
    total_upcoming?: number;
  };
  upcoming_schedules?: Schedule[];
  calendar_schedules?: Schedule[];
  calendar?: {
    view?: string;
    selected_date?: string;
    week_start?: string;
    week_end?: string;
    month_start?: string;
    month_end?: string;
    grid_start?: string;
    grid_end?: string;
  };
};

type ExportRow = {
  Date: string;
  Day: string;
  Shift: string;
  'Start Time': string;
  'End Time': string;
  Station: string;
  'Break (minutes)': number | string;
  Status: string;
};

const dateKey = (date: Date) => {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');

  return `${year}-${month}-${day}`;
};

const parseDate = (value: string) => {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day);
};

const addDays = (date: Date, amount: number) => {
  const result = new Date(date);
  result.setDate(result.getDate() + amount);
  return result;
};

const getMonday = (date: Date) => {
  const result = new Date(date);
  const day = result.getDay();
  result.setDate(result.getDate() - (day === 0 ? 6 : day - 1));
  result.setHours(0, 0, 0, 0);
  return result;
};

const getMonthGrid = (date: Date) => {
  const first = new Date(date.getFullYear(), date.getMonth(), 1);
  const last = new Date(date.getFullYear(), date.getMonth() + 1, 0);

  const start = addDays(first, -first.getDay());
  const end = addDays(last, 6 - last.getDay());

  const days: Date[] = [];

  for (
    let current = new Date(start);
    current <= end;
    current = addDays(current, 1)
  ) {
    days.push(new Date(current));
  }

  return days;
};

const formatTime = (time?: string) => {
  if (!time) return '--';

  const [hourText, minuteText] = time.split(':');
  const hour = Number(hourText);

  if (Number.isNaN(hour)) return time;

  const suffix = hour >= 12 ? 'PM' : 'AM';
  const displayHour = hour % 12 || 12;

  return `${displayHour}:${minuteText || '00'} ${suffix}`;
};

const formatLongDate = (value: string) => {
  return parseDate(value).toLocaleDateString('en-PH', {
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  });
};

const formatShortDate = (value: string) => {
  return parseDate(value).toLocaleDateString('en-PH', {
    month: 'short',
    day: 'numeric',
  });
};

const getShiftColor = (shift?: string) => {
  const value = (shift || '').toLowerCase();

  if (value.includes('morning')) return '#2875CE';
  if (value.includes('mid')) return '#8052C7';
  if (value.includes('closing')) return '#168B7C';
  if (value.includes('graveyard')) return '#51418D';

  return MAROON;
};

const getShiftBackground = (shift?: string) => {
  const value = (shift || '').toLowerCase();

  if (value.includes('morning')) return '#DCEcff';
  if (value.includes('mid')) return '#EEE3FF';
  if (value.includes('closing')) return '#D8F4EF';
  if (value.includes('graveyard')) return '#E7E0FA';

  return '#F1E5E8';
};

/* -------------------------------------------------------
   EXPORT HELPERS
------------------------------------------------------- */

const escapeHtml = (value: string) => {
  return String(value).replace(/[&<>"']/g, (char) => {
    const entities: Record<string, string> = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    };

    return entities[char];
  });
};

const getSchedulePeriod = (date: Date, view: CalendarView) => {
  if (view === 'week') {
    const start = getMonday(date);
    const end = addDays(start, 6);

    return {
      start: dateKey(start),
      end: dateKey(end),
      title: `${formatLongDate(dateKey(start))} – ${formatLongDate(
        dateKey(end)
      )}`,
    };
  }

  const start = new Date(date.getFullYear(), date.getMonth(), 1);
  const end = new Date(date.getFullYear(), date.getMonth() + 1, 0);

  return {
    start: dateKey(start),
    end: dateKey(end),
    title: date.toLocaleDateString('en-PH', {
      month: 'long',
      year: 'numeric',
    }),
  };
};

export default function DashboardScreen() {
  const [dashboard, setDashboard] = useState<DashboardData | null>(null);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState('');

  const [sidebarVisible, setSidebarVisible] = useState(false);

  const [calendarView, setCalendarView] =
    useState<CalendarView>('month');

  const [anchorDate, setAnchorDate] = useState(() => new Date());

  const [selectedDate, setSelectedDate] = useState(() => dateKey(new Date()));

  const [exporting, setExporting] = useState(false);

  const loadDashboard = useCallback(async () => {
    try {
      setError('');

      const token = await SecureStore.getItemAsync('crew_auth_token');

      if (!token) {
        setDashboard(null);
        setError('Your login session was not found. Please log in again.');
        return;
      }

      const params = new URLSearchParams({
        date: dateKey(anchorDate),
        view: calendarView,
      });

      const response = await fetch(`${API_URL}?${params.toString()}`, {
        method: 'GET',
        headers: {
          Authorization: `Bearer ${token}`,
          Accept: 'application/json',
        },
      });

      const result = await response.json();

      if (!response.ok || result.success === false) {
        throw new Error(
          result.message || 'Unable to load your dashboard.'
        );
      }

      setDashboard(result);
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : 'Something went wrong while loading your dashboard.'
      );
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [anchorDate, calendarView]);

  useEffect(() => {
    loadDashboard();
  }, [loadDashboard]);

  const onRefresh = () => {
    setRefreshing(true);
    loadDashboard();
  };

  const handleLogout = () => {
    Alert.alert(
      'Logout',
      'Are you sure you want to log out?',
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Logout',
          style: 'destructive',
          onPress: async () => {
            await SecureStore.deleteItemAsync('crew_auth_token');
            await SecureStore.deleteItemAsync('crew_user');

            setSidebarVisible(false);
            router.replace('/');
          },
        },
      ]
    );
  };

  const crew = dashboard?.crew || {};
  const statistics = dashboard?.statistics || {};

  const schedules = dashboard?.upcoming_schedules || [];
  const calendarSchedules = dashboard?.calendar_schedules || [];

  const weeklyHours = Number(statistics.weekly_hours ?? 0);
  const weeklyShifts = Number(statistics.weekly_shift_count ?? 0);

  const crewName = crew.name || 'Crew Member';
  const crewInitial = crewName.trim().charAt(0).toUpperCase() || 'C';

  const scheduleByDate = useMemo(() => {
    const grouped: Record<string, Schedule[]> = {};

    calendarSchedules.forEach((schedule) => {
      if (!grouped[schedule.shift_date]) {
        grouped[schedule.shift_date] = [];
      }

      grouped[schedule.shift_date].push(schedule);
    });

    return grouped;
  }, [calendarSchedules]);

  const selectedSchedules = scheduleByDate[selectedDate] || [];

  const monthDays = useMemo(
    () => getMonthGrid(anchorDate),
    [anchorDate]
  );

  const weeklyDays = useMemo(() => {
    const monday = getMonday(anchorDate);

    return Array.from({ length: 7 }, (_, index) =>
      addDays(monday, index)
    );
  }, [anchorDate]);

  const changeView = (view: CalendarView) => {
    setCalendarView(view);
  };

  const navigateCalendar = (direction: number) => {
    const next = new Date(anchorDate);

    if (calendarView === 'month') {
      next.setDate(1);
      next.setMonth(next.getMonth() + direction);
    } else {
      next.setDate(next.getDate() + direction * 7);
    }

    setAnchorDate(next);
    setSelectedDate(dateKey(next));
  };

  const handleSelectDate = (date: Date) => {
    setSelectedDate(dateKey(date));
  };

  const monthTitle = anchorDate.toLocaleDateString('en-PH', {
    month: 'long',
    year: 'numeric',
  });

  const weekStart = getMonday(anchorDate);
  const weekEnd = addDays(weekStart, 6);

  const periodTitle =
    calendarView === 'month'
      ? monthTitle
      : `${formatShortDate(dateKey(weekStart))} – ${formatLongDate(
          dateKey(weekEnd)
        )}`;

  const showComingSoon = (section: string) => {
    Alert.alert(
      section,
      'This mobile section will be connected in the next implementation step.'
    );
  };

  /* -------------------------------------------------------
     PRINT / PDF / EXCEL EXPORT
  ------------------------------------------------------- */

  const handleExport = async (type: string) => {
    if (exporting) return;

    try {
      setExporting(true);

      const period = getSchedulePeriod(anchorDate, calendarView);

      // Keep only schedules within the currently selected period.
      // The API should also enforce that only this logged-in crew
      // member's published schedules are returned.
      const filteredSchedules = calendarSchedules.filter((schedule) => {
        const isInPeriod =
          schedule.shift_date >= period.start &&
          schedule.shift_date <= period.end;

        const isPublished =
          !schedule.status ||
          schedule.status.toLowerCase() === 'published';

        return isInPeriod && isPublished;
      });

      const exportRows: ExportRow[] = [];

      // Generate a row for every date in the selected period.
      const startDate = parseDate(period.start);
      const endDate = parseDate(period.end);

      for (
        let current = new Date(startDate);
        current <= endDate;
        current = addDays(current, 1)
      ) {
        const currentKey = dateKey(current);

        const daySchedules = filteredSchedules.filter(
          (schedule) => schedule.shift_date === currentKey
        );

        const dayName = current.toLocaleDateString('en-PH', {
          weekday: 'long',
        });

        if (daySchedules.length === 0) {
          exportRows.push({
            Date: formatLongDate(currentKey),
            Day: dayName,
            Shift: 'Rest / Unassigned',
            'Start Time': '--',
            'End Time': '--',
            Station: '--',
            'Break (minutes)': '--',
            Status: 'No published shift',
          });
        } else {
          daySchedules.forEach((schedule) => {
            exportRows.push({
              Date: formatLongDate(currentKey),
              Day: dayName,
              Shift: schedule.shift_type || 'Shift not specified',
              'Start Time': formatTime(schedule.start_time),
              'End Time': formatTime(schedule.end_time),
              Station: schedule.station_name || 'Not specified',
              'Break (minutes)': Number(schedule.break_minutes ?? 0),
              Status: schedule.status || 'Published',
            });
          });
        }
      }

      const safeCrewName = crewName
        .replace(/[^a-z0-9]/gi, '_')
        .replace(/_+/g, '_');

      const safePeriod = `${period.start}_to_${period.end}`;

      const tableRows = exportRows
        .map(
          (row) => `
            <tr>
              <td>${escapeHtml(row.Date)}</td>
              <td>${escapeHtml(row.Day)}</td>
              <td>${escapeHtml(row.Shift)}</td>
              <td>${escapeHtml(row['Start Time'])}</td>
              <td>${escapeHtml(row['End Time'])}</td>
              <td>${escapeHtml(row.Station)}</td>
              <td>${escapeHtml(String(row['Break (minutes)']))}</td>
              <td>${escapeHtml(row.Status)}</td>
            </tr>
          `
        )
        .join('');

      const html = `
        <!DOCTYPE html>
        <html>
          <head>
            <meta charset="utf-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1" />

            <style>
              body {
                font-family: Arial, sans-serif;
                padding: 24px;
                color: #30262A;
              }

              .header {
                text-align: center;
                border-bottom: 3px solid #701C2C;
                padding-bottom: 16px;
                margin-bottom: 20px;
              }

              h1 {
                color: #701C2C;
                margin-bottom: 5px;
              }

              .subtitle {
                color: #6D6467;
                font-size: 12px;
              }

              .details {
                margin-bottom: 20px;
                line-height: 1.8;
                font-size: 13px;
              }

              table {
                width: 100%;
                border-collapse: collapse;
                font-size: 10px;
              }

              th {
                background: #701C2C;
                color: white;
                padding: 9px 5px;
                text-align: left;
              }

              td {
                border: 1px solid #ddd;
                padding: 8px 5px;
              }

              tr:nth-child(even) {
                background: #FFF8F0;
              }

              .footer {
                margin-top: 25px;
                text-align: center;
                color: #6D6467;
                font-size: 10px;
              }

              @media print {
                body {
                  padding: 10px;
                }

                table {
                  page-break-inside: auto;
                }

                tr {
                  page-break-inside: avoid;
                }
              }
            </style>
          </head>

          <body>
            <div class="header">
              <h1>McSchedulEase</h1>
              <div class="subtitle">CREW SCHEDULING PORTAL</div>
              <h2>My Published Schedule</h2>
            </div>

            <div class="details">
              <strong>Crew Name:</strong> ${escapeHtml(crewName)}<br />
              <strong>Position:</strong> ${escapeHtml(
                crew.position || 'Crew Member'
              )}<br />
              <strong>Schedule Period:</strong> ${escapeHtml(
                period.title
              )}<br />
              <strong>Calendar View:</strong> ${escapeHtml(
                calendarView === 'week' ? 'Weekly' : 'Monthly'
              )}<br />
              <strong>Generated:</strong> ${escapeHtml(
                new Date().toLocaleString('en-PH')
              )}
            </div>

            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Day</th>
                  <th>Shift</th>
                  <th>Start</th>
                  <th>End</th>
                  <th>Station</th>
                  <th>Break</th>
                  <th>Status</th>
                </tr>
              </thead>

              <tbody>
                ${tableRows}
              </tbody>
            </table>

            <div class="footer">
              McSchedulEase | Crew Scheduling Portal | 2026
            </div>
          </body>
        </html>
      `;

      // PRINT
      if (type === 'Print') {
        await Print.printAsync({
          html,
        });

        return;
      }

      // PDF
      if (type === 'PDF') {
        const pdf = await Print.printToFileAsync({
          html,
          base64: false,
        });

        const sharingAvailable = await Sharing.isAvailableAsync();

        if (!sharingAvailable) {
          Alert.alert(
            'PDF Created',
            `Your PDF was created at:\n${pdf.uri}\n\nFile sharing is not available on this device.`
          );

          return;
        }

        await Sharing.shareAsync(pdf.uri, {
          mimeType: 'application/pdf',
          dialogTitle: 'Save or Share Crew Schedule PDF',
          UTI: 'com.adobe.pdf',
        });

        return;
      }

      // EXCEL
      if (type === 'Excel') {
        const worksheet = XLSX.utils.json_to_sheet(exportRows);

        worksheet['!cols'] = [
          { wch: 22 },
          { wch: 15 },
          { wch: 20 },
          { wch: 15 },
          { wch: 15 },
          { wch: 24 },
          { wch: 18 },
          { wch: 22 },
        ];

        const workbook = XLSX.utils.book_new();

        XLSX.utils.book_append_sheet(
          workbook,
          worksheet,
          'Crew Schedule'
        );

        const excelBase64 = XLSX.write(workbook, {
          bookType: 'xlsx',
          type: 'base64',
        });

        if (!FileSystem.cacheDirectory) {
          throw new Error(
            'The device cache directory is unavailable.'
          );
        }

        const fileUri =
          `${FileSystem.cacheDirectory}McSchedulEase_${safeCrewName}_${safePeriod}.xlsx`;

        await FileSystem.writeAsStringAsync(fileUri, excelBase64, {
          encoding: FileSystem.EncodingType.Base64,
        });

        const sharingAvailable = await Sharing.isAvailableAsync();

        if (!sharingAvailable) {
          Alert.alert(
            'Excel Created',
            `Your Excel file was created at:\n${fileUri}\n\nFile sharing is not available on this device.`
          );

          return;
        }

        await Sharing.shareAsync(fileUri, {
          mimeType:
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          dialogTitle: 'Save or Share Crew Schedule Excel File',
          UTI: 'org.openxmlformats.spreadsheetml.sheet',
        });

        return;
      }
    } catch (err) {
      console.error('Schedule export error:', err);

      Alert.alert(
        'Export Failed',
        err instanceof Error
          ? err.message
          : `Unable to complete the ${type} export. Please try again.`
      );
    } finally {
      setExporting(false);
    }
  };

  if (loading) {
    return (
      <View style={styles.center}>
        <StatusBar barStyle="light-content" />
        <ActivityIndicator size="large" color={MAROON} />
        <Text style={styles.loadingText}>Loading your dashboard...</Text>
      </View>
    );
  }

  if (error && !dashboard) {
    return (
      <View style={styles.center}>
        <StatusBar barStyle="dark-content" />

        <Text style={styles.errorTitle}>Unable to Load Dashboard</Text>
        <Text style={styles.errorText}>{error}</Text>

        <Pressable
          style={styles.retryButton}
          onPress={() => {
            setLoading(true);
            loadDashboard();
          }}
        >
          <Text style={styles.retryButtonText}>Try Again</Text>
        </Pressable>

        <Pressable onPress={handleLogout} style={styles.logoutLink}>
          <Text style={styles.logoutText}>Log out</Text>
        </Pressable>
      </View>
    );
  }

  return (
    <View style={styles.container}>
      <StatusBar barStyle="light-content" />

      <CrewSidebar
        visible={sidebarVisible}
        onClose={() => setSidebarVisible(false)}
        onLogout={handleLogout}
      />

      <ScrollView
        showsVerticalScrollIndicator={false}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={onRefresh}
            tintColor={MAROON}
          />
        }
      >
        {/* HEADER */}

        <View style={styles.header}>
          <View style={styles.headerTop}>
            <Pressable
              style={styles.menuButton}
              onPress={() => setSidebarVisible(true)}
            >
              <Text style={styles.menuIcon}>☰</Text>
            </Pressable>

            <View style={styles.brandContainer}>
              <Text style={styles.brand}>McSchedulEase</Text>
              <Text style={styles.brandSubtitle}>CREW PORTAL</Text>
            </View>

            <Pressable
              style={styles.headerProfile}
              onPress={() => showComingSoon('Settings')}
            >
              <Text style={styles.headerProfileText}>⚙</Text>
            </Pressable>
          </View>

          <View style={styles.headerUser}>
            <View style={styles.headerAvatar}>
              <Text style={styles.headerAvatarText}>{crewInitial}</Text>
            </View>

            <View style={styles.headerUserInfo}>
              <Text style={styles.headerUserName}>{crewName}</Text>
              <Text style={styles.headerUserRole}>Crew Member</Text>
            </View>
          </View>
        </View>

        <View style={styles.content}>
          {/* PROFILE BANNER */}

          <View style={styles.profileBanner}>
            <View style={styles.profileIntro}>
              <View style={styles.profileAvatar}>
                <Text style={styles.profileAvatarText}>
                  {crewInitial}
                </Text>
              </View>

              <View style={styles.profileIntroText}>
                <Text style={styles.greeting}>Hi, {crewName}!</Text>
                <Text style={styles.profilePosition}>
                  Crew Member · {crew.position || 'Crew Member'}
                </Text>
              </View>
            </View>

            <View style={styles.publishedPill}>
              <Text style={styles.publishedText}>
                {schedules.length > 0
                  ? '✓ Schedule Published'
                  : '● No Upcoming Published Schedule'}
              </Text>
            </View>
          </View>

          {/* WEEKLY STATISTICS */}

          <View style={styles.statsContainer}>
            <View style={styles.statCard}>
              <View style={styles.statIconBox}>
                <Text style={styles.statIcon}>◷</Text>
              </View>

              <Text style={styles.statNumber}>
                {weeklyHours.toFixed(1)} hrs
              </Text>

              <Text style={styles.statLabel}>Scheduled this week</Text>
            </View>

            <View style={styles.statCard}>
              <View style={styles.statIconBox}>
                <Text style={styles.statIcon}>▦</Text>
              </View>

              <Text style={styles.statNumber}>
                {weeklyShifts} shifts
              </Text>

              <Text style={styles.statLabel}>
                Assigned shifts this week
              </Text>
            </View>
          </View>

          {/* MY SCHEDULE */}

          <View style={styles.card}>
            <View style={styles.sectionHeading}>
              <View>
                <Text style={styles.sectionTitle}>My Schedule</Text>
                <Text style={styles.sectionSubtitle}>
                  Your published crew schedule
                </Text>
              </View>
            </View>

            {/* VIEW SWITCH */}

            <View style={styles.viewSwitch}>
              <Pressable
                onPress={() => changeView('week')}
                style={[
                  styles.viewButton,
                  calendarView === 'week' && styles.viewButtonActive,
                ]}
              >
                <Text
                  style={[
                    styles.viewButtonText,
                    calendarView === 'week' && styles.viewButtonTextActive,
                  ]}
                >
                  Weekly
                </Text>
              </Pressable>

              <Pressable
                onPress={() => changeView('month')}
                style={[
                  styles.viewButton,
                  calendarView === 'month' && styles.viewButtonActive,
                ]}
              >
                <Text
                  style={[
                    styles.viewButtonText,
                    calendarView === 'month' && styles.viewButtonTextActive,
                  ]}
                >
                  Monthly
                </Text>
              </Pressable>
            </View>

            {/* CALENDAR NAVIGATION */}

            <View style={styles.calendarNavigation}>
              <Pressable
                style={styles.calendarArrow}
                onPress={() => navigateCalendar(-1)}
              >
                <Text style={styles.calendarArrowText}>‹</Text>
              </Pressable>

              <Text style={styles.calendarTitle}>{periodTitle}</Text>

              <Pressable
                style={styles.calendarArrow}
                onPress={() => navigateCalendar(1)}
              >
                <Text style={styles.calendarArrowText}>›</Text>
              </Pressable>
            </View>

            {/* MONTHLY CALENDAR */}

            {calendarView === 'month' && (
              <View>
                <View style={styles.monthGrid}>
                  {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(
                    (day) => (
                      <View key={day} style={styles.monthWeekday}>
                        <Text style={styles.monthWeekdayText}>{day}</Text>
                      </View>
                    )
                  )}

                  {monthDays.map((date) => {
                    const key = dateKey(date);
                    const daySchedules = scheduleByDate[key] || [];

                    const isCurrentMonth =
                      date.getMonth() === anchorDate.getMonth();

                    const isSelected = key === selectedDate;
                    const isToday = key === dateKey(new Date());

                    return (
                      <Pressable
                        key={key}
                        style={[
                          styles.monthDay,
                          !isCurrentMonth && styles.monthDayMuted,
                          isToday && styles.monthDayToday,
                          isSelected && styles.monthDaySelected,
                        ]}
                        onPress={() => handleSelectDate(date)}
                      >
                        <View
                          style={[
                            styles.dayNumberCircle,
                            isToday && styles.todayCircle,
                          ]}
                        >
                          <Text
                            style={[
                              styles.monthDayNumber,
                              !isCurrentMonth && styles.mutedDayNumber,
                              isToday && styles.todayNumber,
                            ]}
                          >
                            {date.getDate()}
                          </Text>
                        </View>

                        {daySchedules.slice(0, 2).map((schedule) => (
                          <View
                            key={schedule.id}
                            style={[
                              styles.monthShift,
                              {
                                backgroundColor: getShiftBackground(
                                  schedule.shift_type
                                ),
                                borderLeftColor: getShiftColor(
                                  schedule.shift_type
                                ),
                              },
                            ]}
                          >
                            <Text
                              numberOfLines={1}
                              style={[
                                styles.monthShiftText,
                                {
                                  color: getShiftColor(schedule.shift_type),
                                },
                              ]}
                            >
                              {schedule.shift_type}
                            </Text>
                          </View>
                        ))}

                        {daySchedules.length > 2 && (
                          <Text style={styles.moreShifts}>
                            +{daySchedules.length - 2} more
                          </Text>
                        )}

                        {daySchedules.length > 0 && (
                          <View style={styles.scheduleDot} />
                        )}
                      </Pressable>
                    );
                  })}
                </View>
              </View>
            )}

            {/* WEEKLY CALENDAR */}

            {calendarView === 'week' && (
              <View style={styles.weekList}>
                {weeklyDays.map((date) => {
                  const key = dateKey(date);
                  const daySchedules = scheduleByDate[key] || [];
                  const isSelected = key === selectedDate;
                  const isToday = key === dateKey(new Date());

                  return (
                    <Pressable
                      key={key}
                      style={[
                        styles.weekDayCard,
                        isSelected && styles.weekDaySelected,
                      ]}
                      onPress={() => handleSelectDate(date)}
                    >
                      <View style={styles.weekDayHeading}>
                        <View>
                          <Text style={styles.weekDayName}>
                            {date.toLocaleDateString('en-PH', {
                              weekday: 'long',
                            })}
                          </Text>
                          <Text style={styles.weekDayDate}>
                            {formatLongDate(key)}
                          </Text>
                        </View>

                        {isToday && (
                          <Text style={styles.todayBadge}>TODAY</Text>
                        )}
                      </View>

                      {daySchedules.length === 0 ? (
                        <Text style={styles.noShiftSmall}>
                          No published shift
                        </Text>
                      ) : (
                        daySchedules.map((schedule) => (
                          <View
                            key={schedule.id}
                            style={[
                              styles.weekShift,
                              {
                                borderLeftColor: getShiftColor(
                                  schedule.shift_type
                                ),
                                backgroundColor: getShiftBackground(
                                  schedule.shift_type
                                ),
                              },
                            ]}
                          >
                            <Text
                              style={[
                                styles.weekShiftName,
                                { color: getShiftColor(schedule.shift_type) },
                              ]}
                            >
                              {schedule.shift_type}
                            </Text>

                            <Text style={styles.weekShiftTime}>
                              {formatTime(schedule.start_time)} –{' '}
                              {formatTime(schedule.end_time)}
                            </Text>

                            <Text style={styles.weekShiftStation}>
                              {schedule.station_name || 'Station not specified'}
                            </Text>
                          </View>
                        ))
                      )}
                    </Pressable>
                  );
                })}
              </View>
            )}

            {/* SELECTED DATE DETAILS */}

            <View style={styles.selectedDayPanel}>
              <Text style={styles.selectedDayTitle}>
                Schedule for {formatLongDate(selectedDate)}
              </Text>

              {selectedSchedules.length === 0 ? (
                <View style={styles.emptySchedule}>
                  <Text style={styles.emptyScheduleText}>
                    No published shift on this date.
                  </Text>

                  <Text style={styles.emptyScheduleSubtext}>
                    No assigned shift is shown as a rest / unassigned day.
                  </Text>
                </View>
              ) : (
                selectedSchedules.map((schedule) => (
                  <View
                    key={schedule.id}
                    style={[
                      styles.selectedShift,
                      {
                        borderLeftColor: getShiftColor(schedule.shift_type),
                      },
                    ]}
                  >
                    <Text style={styles.selectedShiftTitle}>
                      {schedule.shift_type} ·{' '}
                      {formatTime(schedule.start_time)} –{' '}
                      {formatTime(schedule.end_time)}
                    </Text>

                    <Text style={styles.selectedShiftInfo}>
                      Station: {schedule.station_name || 'Not specified'}
                    </Text>

                    <Text style={styles.selectedShiftInfo}>
                      Status: {schedule.status || 'Published'}
                    </Text>
                  </View>
                ))
              )}
            </View>

            {/* SHIFT LEGEND */}

            <Text style={styles.legendTitle}>Shift Types</Text>

            <View style={styles.legend}>
              {[
                { name: 'Morning', color: '#2875CE' },
                { name: 'Mid', color: '#8052C7' },
                { name: 'Closing', color: '#168B7C' },
                { name: 'Graveyard', color: '#51418D' },
              ].map((item) => (
                <View key={item.name} style={styles.legendItem}>
                  <View
                    style={[
                      styles.legendDot,
                      { backgroundColor: item.color },
                    ]}
                  />
                  <Text style={styles.legendText}>{item.name}</Text>
                </View>
              ))}
            </View>

            {/* EXPORT ACTIONS */}

            <View style={styles.exportActions}>
              <Pressable
                style={[
                  styles.exportButton,
                  exporting && styles.exportButtonDisabled,
                ]}
                disabled={exporting}
                onPress={() => handleExport('Print')}
              >
                <Text style={styles.exportIcon}>▣</Text>
                <Text style={styles.exportText}>
                  {exporting ? 'Please wait' : 'Print'}
                </Text>
              </Pressable>

              <Pressable
                style={[
                  styles.exportButton,
                  exporting && styles.exportButtonDisabled,
                ]}
                disabled={exporting}
                onPress={() => handleExport('PDF')}
              >
                <Text style={styles.exportIcon}>▤</Text>
                <Text style={styles.exportText}>PDF</Text>
              </Pressable>

              <Pressable
                style={[
                  styles.exportButton,
                  exporting && styles.exportButtonDisabled,
                ]}
                disabled={exporting}
                onPress={() => handleExport('Excel')}
              >
                <Text style={styles.exportIcon}>▦</Text>
                <Text style={styles.exportText}>Excel</Text>
              </Pressable>
            </View>
          </View>

          {/* AVAILABILITY */}

          <View style={styles.card}>
            <View style={styles.quickHeading}>
              <View style={styles.quickIcon}>
                <Text style={styles.quickIconText}>◉</Text>
              </View>

              <Text style={styles.quickTitle}>
                My Availability & Preferences
              </Text>
            </View>

            <Text style={styles.quickDescription}>
              Manage your availability and preferred shifts.
            </Text>

            <Pressable
              style={styles.primaryButton}
              onPress={() => showComingSoon('My Availability & Preferences')}
            >
              <Text style={styles.primaryButtonText}>
                Manage Preferences
              </Text>
            </Pressable>

            <Text style={styles.noteText}>
              Your preferences guide scheduling but remain subject to
              staffing needs, skills, and scheduling rules.
            </Text>
          </View>

          {/* INQUIRIES */}

          <View style={styles.card}>
            <View style={styles.quickHeading}>
              <View style={styles.quickIcon}>
                <Text style={styles.quickIconText}>✉</Text>
              </View>

              <Text style={styles.quickTitle}>
                Schedule Inquiries & Concerns
              </Text>
            </View>

            <Text style={styles.quickDescription}>
              Need help with your schedule? Contact your manager through
              the inquiry page.
            </Text>

            <Pressable
              style={styles.primaryButton}
              onPress={() => showComingSoon('Schedule Inquiries')}
            >
              <Text style={styles.primaryButtonText}>
                Contact Your Manager
              </Text>
            </Pressable>
          </View>

          {/* NOTIFICATIONS */}

          <View style={styles.card}>
            <View style={styles.quickHeading}>
              <View style={styles.quickIcon}>
                <Text style={styles.quickIconText}>♢</Text>
              </View>

              <Text style={styles.quickTitle}>
                Schedule Notifications
              </Text>
            </View>

            <Text style={styles.quickDescription}>
              Review your schedule updates and other notifications.
            </Text>

            <Pressable
              style={styles.outlineButton}
              onPress={() => showComingSoon('Schedule Notifications')}
            >
              <Text style={styles.outlineButtonText}>
                View Notifications
              </Text>
            </Pressable>
          </View>

          {/* PROFILE */}

          <View style={styles.card}>
            <View style={styles.quickHeading}>
              <View style={styles.quickIcon}>
                <Text style={styles.quickIconText}>♙</Text>
              </View>

              <Text style={styles.quickTitle}>My Profile</Text>
            </View>

            <View style={styles.profileDetails}>
              <View style={styles.profileDetail}>
                <Text style={styles.profileDetailLabel}>Position</Text>
                <Text style={styles.profileDetailValue}>
                  {crew.position || 'Crew Member'}
                </Text>
              </View>

              <View style={styles.profileDetail}>
                <Text style={styles.profileDetailLabel}>Work Status</Text>
                <Text style={styles.profileDetailValue}>
                  {crew.work_status || 'Active'}
                </Text>
              </View>

              <View style={styles.profileDetail}>
                <Text style={styles.profileDetailLabel}>Email</Text>
                <Text style={styles.profileDetailValue}>
                  {crew.email || 'Not provided'}
                </Text>
              </View>

              <View style={styles.profileDetail}>
                <Text style={styles.profileDetailLabel}>Contact</Text>
                <Text style={styles.profileDetailValue}>
                  {crew.contact || 'Not provided'}
                </Text>
              </View>
            </View>

            <Pressable
              style={styles.outlineButton}
              onPress={() => showComingSoon('My Profile')}
            >
              <Text style={styles.outlineButtonText}>View My Profile</Text>
            </Pressable>
          </View>

          {/* FOOTER */}

          <View style={styles.footer}>
            <Text style={styles.footerBrand}>McSchedulEase</Text>
            <Text style={styles.footerText}>
              © 2026 | Crew Scheduling Portal
            </Text>
          </View>
        </View>
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: BACKGROUND,
  },

  center: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 25,
    backgroundColor: BACKGROUND,
  },

  loadingText: {
    marginTop: 15,
    color: MUTED,
  },

  errorTitle: {
    fontSize: 21,
    fontWeight: '900',
    color: MAROON,
    marginBottom: 10,
  },

  errorText: {
    color: MUTED,
    textAlign: 'center',
    lineHeight: 22,
    marginBottom: 20,
  },

  retryButton: {
    backgroundColor: MAROON,
    paddingHorizontal: 25,
    paddingVertical: 13,
    borderRadius: 10,
  },

  retryButtonText: {
    color: '#FFFFFF',
    fontWeight: '800',
  },

  logoutLink: {
    marginTop: 18,
    padding: 10,
  },

  logoutText: {
    color: MAROON,
    fontWeight: '700',
  },

  header: {
    backgroundColor: MAROON,
    paddingTop: 48,
    paddingHorizontal: 18,
    paddingBottom: 22,
  },

  headerTop: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 24,
  },

  menuButton: {
    width: 42,
    height: 42,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#FFFFFF18',
    borderRadius: 10,
  },

  menuIcon: {
    color: '#FFFFFF',
    fontSize: 23,
    fontWeight: '800',
  },

  brandContainer: {
    flex: 1,
    marginLeft: 12,
  },

  brand: {
    color: YELLOW,
    fontSize: 20,
    fontWeight: '900',
  },

  brandSubtitle: {
    color: PALE_YELLOW,
    fontSize: 9,
    letterSpacing: 2,
    marginTop: 3,
  },

  headerProfile: {
    width: 42,
    height: 42,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#FFFFFF18',
    borderRadius: 10,
  },

  headerProfileText: {
    color: '#FFFFFF',
    fontSize: 23,
  },

  headerUser: {
    flexDirection: 'row',
    alignItems: 'center',
  },

  headerAvatar: {
    width: 43,
    height: 43,
    borderRadius: 22,
    backgroundColor: YELLOW,
    alignItems: 'center',
    justifyContent: 'center',
  },

  headerAvatarText: {
    color: MAROON,
    fontSize: 19,
    fontWeight: '900',
  },

  headerUserInfo: {
    marginLeft: 12,
  },

  headerUserName: {
    color: '#FFFFFF',
    fontSize: 15,
    fontWeight: '800',
  },

  headerUserRole: {
    color: PALE_YELLOW,
    fontSize: 12,
    marginTop: 4,
  },

  content: {
    padding: 16,
  },

  profileBanner: {
    backgroundColor: '#F5C542',
    borderBottomWidth: 4,
    borderBottomColor: MAROON,
    borderRadius: 13,
    padding: 15,
    marginBottom: 15,
  },

  profileIntro: {
    flexDirection: 'row',
    alignItems: 'center',
  },

  profileAvatar: {
    width: 46,
    height: 46,
    borderRadius: 23,
    backgroundColor: MAROON,
    alignItems: 'center',
    justifyContent: 'center',
  },

  profileAvatarText: {
    color: YELLOW,
    fontSize: 19,
    fontWeight: '900',
  },

  profileIntroText: {
    flex: 1,
    marginLeft: 12,
  },

  greeting: {
    color: DARK_MAROON,
    fontSize: 18,
    fontWeight: '900',
  },

  profilePosition: {
    color: '#57303A',
    fontSize: 11,
    marginTop: 5,
  },

  publishedPill: {
    alignSelf: 'flex-start',
    backgroundColor: '#FFFFFFB8',
    paddingVertical: 8,
    paddingHorizontal: 11,
    borderRadius: 20,
    marginTop: 14,
  },

  publishedText: {
    color: DARK_MAROON,
    fontSize: 10,
    fontWeight: '800',
  },

  statsContainer: {
    flexDirection: 'row',
    gap: 11,
    marginBottom: 16,
  },

  statCard: {
    flex: 1,
    backgroundColor: '#FFFFFF',
    padding: 14,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: '#F0E5D9',
    elevation: 2,
  },

  statIconBox: {
    width: 35,
    height: 35,
    backgroundColor: PALE_YELLOW,
    borderRadius: 9,
    alignItems: 'center',
    justifyContent: 'center',
  },

  statIcon: {
    color: MAROON,
    fontSize: 21,
    fontWeight: '800',
  },

  statNumber: {
    color: MAROON,
    fontSize: 19,
    fontWeight: '900',
    marginTop: 11,
  },

  statLabel: {
    color: MUTED,
    fontSize: 10,
    marginTop: 5,
    lineHeight: 15,
  },

  card: {
    backgroundColor: '#FFFFFF',
    borderRadius: 13,
    borderWidth: 1,
    borderColor: '#F0E5D9',
    padding: 15,
    marginBottom: 15,
    elevation: 2,
  },

  sectionHeading: {
    marginBottom: 15,
  },

  sectionTitle: {
    color: MAROON,
    fontSize: 18,
    fontWeight: '900',
  },

  sectionSubtitle: {
    color: MUTED,
    fontSize: 11,
    marginTop: 5,
  },

  viewSwitch: {
    flexDirection: 'row',
    alignSelf: 'flex-start',
    backgroundColor: '#F5F1ED',
    padding: 3,
    borderRadius: 8,
    marginBottom: 15,
  },

  viewButton: {
    paddingVertical: 8,
    paddingHorizontal: 19,
    borderRadius: 6,
  },

  viewButtonActive: {
    backgroundColor: MAROON,
  },

  viewButtonText: {
    color: MUTED,
    fontSize: 11,
    fontWeight: '700',
  },

  viewButtonTextActive: {
    color: '#FFFFFF',
  },

  calendarNavigation: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: 13,
  },

  calendarArrow: {
    width: 34,
    height: 34,
    borderRadius: 8,
    backgroundColor: PALE_YELLOW,
    justifyContent: 'center',
    alignItems: 'center',
  },

  calendarArrowText: {
    color: MAROON,
    fontSize: 25,
    fontWeight: '800',
    lineHeight: 28,
  },

  calendarTitle: {
    color: TEXT,
    fontSize: 13,
    fontWeight: '900',
  },

  monthGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    borderTopWidth: 1,
    borderLeftWidth: 1,
    borderColor: '#EDE3D8',
  },

  monthWeekday: {
    width: '14.2857%',
    minHeight: 34,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: PALE_YELLOW,
    borderRightWidth: 1,
    borderBottomWidth: 1,
    borderColor: '#EDE3D8',
  },

  monthWeekdayText: {
    color: DARK_MAROON,
    fontSize: 9,
    fontWeight: '900',
  },

  monthDay: {
    width: '14.2857%',
    minHeight: 76,
    padding: 3,
    backgroundColor: '#FFFFFF',
    borderRightWidth: 1,
    borderBottomWidth: 1,
    borderColor: '#EDE3D8',
  },

  monthDayMuted: {
    backgroundColor: '#F7F7F8',
  },

  monthDayToday: {
    backgroundColor: '#EFF6FF',
  },

  monthDaySelected: {
    borderWidth: 2,
    borderColor: '#E5AD13',
  },

  dayNumberCircle: {
    width: 21,
    height: 21,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 11,
    marginBottom: 3,
  },

  todayCircle: {
    backgroundColor: '#3B82F6',
  },

  monthDayNumber: {
    color: TEXT,
    fontSize: 10,
    fontWeight: '700',
  },

  mutedDayNumber: {
    color: '#B5BAC3',
  },

  todayNumber: {
    color: '#FFFFFF',
  },

  monthShift: {
    borderLeftWidth: 2,
    borderRadius: 3,
    paddingHorizontal: 2,
    paddingVertical: 2,
    marginTop: 2,
  },

  monthShiftText: {
    fontSize: 7,
    fontWeight: '800',
  },

  moreShifts: {
    color: MAROON,
    fontSize: 7,
    fontWeight: '900',
    marginTop: 2,
  },

  scheduleDot: {
    width: 4,
    height: 4,
    borderRadius: 2,
    backgroundColor: MAROON,
    position: 'absolute',
    top: 5,
    right: 4,
  },

  weekList: {
    gap: 9,
  },

  weekDayCard: {
    padding: 11,
    borderWidth: 1,
    borderColor: '#EEE3D8',
    borderRadius: 9,
    backgroundColor: '#FFFFFF',
  },

  weekDaySelected: {
    borderColor: YELLOW,
    borderWidth: 2,
  },

  weekDayHeading: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 8,
  },

  weekDayName: {
    color: MAROON,
    fontSize: 12,
    fontWeight: '900',
  },

  weekDayDate: {
    color: MUTED,
    fontSize: 10,
    marginTop: 3,
  },

  todayBadge: {
    color: '#FFFFFF',
    backgroundColor: '#3B82F6',
    overflow: 'hidden',
    paddingHorizontal: 7,
    paddingVertical: 4,
    borderRadius: 5,
    fontSize: 8,
    fontWeight: '900',
  },

  noShiftSmall: {
    color: MUTED,
    fontSize: 10,
    fontStyle: 'italic',
  },

  weekShift: {
    borderLeftWidth: 4,
    padding: 9,
    borderRadius: 6,
    marginTop: 5,
  },

  weekShiftName: {
    fontSize: 12,
    fontWeight: '900',
  },

  weekShiftTime: {
    color: TEXT,
    fontSize: 10,
    marginTop: 4,
  },

  weekShiftStation: {
    color: MUTED,
    fontSize: 9,
    marginTop: 3,
  },

  selectedDayPanel: {
    backgroundColor: '#FFFDF8',
    borderWidth: 1,
    borderColor: '#F0E5D9',
    borderRadius: 9,
    padding: 12,
    marginTop: 15,
  },

  selectedDayTitle: {
    color: MAROON,
    fontSize: 12,
    fontWeight: '900',
    marginBottom: 10,
  },

  emptySchedule: {
    backgroundColor: '#F8F8F8',
    borderRadius: 7,
    padding: 12,
  },

  emptyScheduleText: {
    color: MUTED,
    fontSize: 11,
    fontWeight: '700',
  },

  emptyScheduleSubtext: {
    color: MUTED,
    fontSize: 10,
    lineHeight: 16,
    marginTop: 5,
  },

  selectedShift: {
    backgroundColor: '#FFFFFF',
    borderLeftWidth: 4,
    borderRadius: 7,
    padding: 10,
    marginTop: 6,
  },

  selectedShiftTitle: {
    color: TEXT,
    fontSize: 11,
    fontWeight: '900',
  },

  selectedShiftInfo: {
    color: MUTED,
    fontSize: 10,
    marginTop: 5,
  },

  legendTitle: {
    color: MAROON,
    fontSize: 11,
    fontWeight: '900',
    marginTop: 15,
    marginBottom: 8,
  },

  legend: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 12,
  },

  legendItem: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
  },

  legendDot: {
    width: 9,
    height: 9,
    borderRadius: 3,
  },

  legendText: {
    color: MUTED,
    fontSize: 9,
  },

  exportActions: {
    flexDirection: 'row',
    gap: 7,
    marginTop: 17,
  },

  exportButton: {
    flex: 1,
    minHeight: 55,
    borderWidth: 1,
    borderColor: '#E4B938',
    backgroundColor: '#FFFFFF',
    borderRadius: 8,
    alignItems: 'center',
    justifyContent: 'center',
  },

  exportButtonDisabled: {
    opacity: 0.5,
  },

  exportIcon: {
    color: MAROON,
    fontSize: 17,
    fontWeight: '800',
  },

  exportText: {
    color: DARK_MAROON,
    fontSize: 9,
    fontWeight: '800',
    marginTop: 3,
  },

  quickHeading: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    marginBottom: 10,
  },

  quickIcon: {
    width: 34,
    height: 34,
    backgroundColor: MAROON,
    borderRadius: 8,
    alignItems: 'center',
    justifyContent: 'center',
  },

  quickIconText: {
    color: YELLOW,
    fontSize: 18,
    fontWeight: '900',
  },

  quickTitle: {
    flex: 1,
    color: MAROON,
    fontSize: 13,
    fontWeight: '900',
  },

  quickDescription: {
    color: MUTED,
    fontSize: 11,
    lineHeight: 18,
    marginBottom: 13,
  },

  primaryButton: {
    backgroundColor: MAROON,
    borderRadius: 8,
    padding: 12,
    alignItems: 'center',
  },

  primaryButtonText: {
    color: '#FFFFFF',
    fontSize: 11,
    fontWeight: '900',
  },

  outlineButton: {
    borderWidth: 1,
    borderColor: '#E4B938',
    backgroundColor: '#FFFFFF',
    borderRadius: 8,
    padding: 12,
    alignItems: 'center',
    marginTop: 5,
  },

  outlineButtonText: {
    color: MAROON,
    fontSize: 11,
    fontWeight: '900',
  },

  noteText: {
    color: MUTED,
    fontSize: 9,
    lineHeight: 15,
    marginTop: 10,
  },

  profileDetails: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
    marginBottom: 12,
  },

  profileDetail: {
    width: '48%',
    flexGrow: 1,
    backgroundColor: '#FAFAFA',
    borderWidth: 1,
    borderColor: '#EEE3D8',
    borderRadius: 7,
    padding: 10,
  },

  profileDetailLabel: {
    color: MUTED,
    fontSize: 9,
    marginBottom: 5,
  },

  profileDetailValue: {
    color: TEXT,
    fontSize: 10,
    fontWeight: '800',
  },

  footer: {
    alignItems: 'center',
    paddingVertical: 20,
  },

  footerBrand: {
    color: MAROON,
    fontSize: 13,
    fontWeight: '900',
  },

  footerText: {
    color: '#9A8E90',
    fontSize: 10,
    marginTop: 5,
  },
});