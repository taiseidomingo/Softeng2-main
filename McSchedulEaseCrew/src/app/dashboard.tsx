import React, { useCallback, useEffect, useMemo, useState } from 'react';

import {
  View,
  Text,
  StyleSheet,
  StatusBar,
  ScrollView,
  ActivityIndicator,
  Pressable,
  Platform,
} from 'react-native';

import * as SecureStore from '@/lib/secure-storage';
import { API_ENDPOINTS } from '@/constants/api';
import { router } from 'expo-router';

import * as Print from 'expo-print';
import * as Sharing from 'expo-sharing';
import * as FileSystem from 'expo-file-system/legacy';
import * as XLSX from 'xlsx';

import CrewShell from '@/components/CrewShell';
import { Brand, SHIFT_LEGEND, shiftColors } from '@/constants/brand';
import { useResponsive } from '@/hooks/use-responsive';
import { confirmAction, showMessage } from '@/lib/dialogs';
import { crewApi, logoutCrew } from '@/lib/crew-api';

const API_URL = API_ENDPOINTS.dashboard;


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

const getShiftColor = (shift?: string) => shiftColors(shift).strong;

const getShiftBackground = (shift?: string) => shiftColors(shift).soft;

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

  const { isDesktop, isPhone, width } = useResponsive();
  // Extra-wide screens have room for shift times in the month grid and a
  // single summary row.
  const isWide = width >= 1500;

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

  const handleLogout = async () => {
    const confirmed = await confirmAction(
      'Log out',
      'Do you want to log out of McSchedulEase?',
      'Log out'
    );

    if (!confirmed) return;

    await logoutCrew();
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

  // Counts for the "More for you" cards (unread notifications, pending requests...).
  const [summary, setSummary] = useState<Record<string, number>>({});

  useEffect(() => {
    crewApi<{ summary: Record<string, number> }>('summary')
      .then((r) => setSummary(r.summary || {}))
      .catch(() => undefined);
  }, [dashboard]);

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

      // WEB: print the schedule from a new tab (the browser's print dialog
      // also offers "Save as PDF").
      if (Platform.OS === 'web' && (type === 'Print' || type === 'PDF')) {
        const printWindow = window.open('', '_blank');

        if (!printWindow) {
          throw new Error('Allow pop-ups for this site to print your schedule.');
        }

        printWindow.document.write(html);
        printWindow.document.close();
        printWindow.focus();
        setTimeout(() => printWindow.print(), 300);

        return;
      }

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
          showMessage(
            'PDF created',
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

        if (Platform.OS === 'web') {
          XLSX.writeFile(
            workbook,
            `McSchedulEase_${safeCrewName}_${safePeriod}.xlsx`
          );

          return;
        }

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
          showMessage(
            'Excel file created',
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

      showMessage(
        'Export failed',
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
        <StatusBar barStyle="dark-content" />
        <ActivityIndicator size="large" color={Brand.maroon} />
        <Text style={styles.loadingText}>Loading your dashboard…</Text>
      </View>
    );
  }

  if (error && !dashboard) {
    return (
      <View style={styles.center}>
        <StatusBar barStyle="dark-content" />

        <View style={styles.errorCard}>
          <Text style={styles.errorTitle}>Your dashboard did not load</Text>
          <Text style={styles.errorText}>{error}</Text>

          <Pressable
            style={styles.primaryButton}
            onPress={() => {
              setLoading(true);
              loadDashboard();
            }}
          >
            <Text style={styles.primaryButtonText}>Try again</Text>
          </Pressable>

          <Pressable onPress={handleLogout} style={styles.textButton}>
            <Text style={styles.textButtonText}>Log out</Text>
          </Pressable>
        </View>
      </View>
    );
  }

  const firstName = crewName.split(' ')[0] || crewName;
  const nextShift = schedules[0];
  const todayKey = dateKey(new Date());
  const columns = isDesktop ? 2 : isPhone ? 1 : 2;

  const renderShiftChip = (schedule: Schedule, compact: boolean) => {
    const colors = shiftColors(schedule.shift_type);

    if (compact) {
      return (
        <View
          key={schedule.id}
          style={[styles.monthShiftBar, { backgroundColor: colors.strong }]}
        />
      );
    }

    return (
      <View
        key={schedule.id}
        style={[
          styles.monthShift,
          { backgroundColor: colors.soft, borderLeftColor: colors.strong },
        ]}
      >
        <Text numberOfLines={1} style={[styles.monthShiftText, { color: colors.strong }]}>
          {schedule.shift_type}
        </Text>
        {isWide && (
          <Text numberOfLines={1} style={styles.monthShiftTime}>
            {formatTime(schedule.start_time)}
          </Text>
        )}
      </View>
    );
  };

  const calendarCard = (
    <View style={[styles.card, styles.calendarCard]}>
      <View style={styles.calendarToolbar}>
        <View style={styles.calendarNavigation}>
          <Pressable
            style={styles.calendarArrow}
            onPress={() => navigateCalendar(-1)}
            accessibilityLabel="Previous"
          >
            <Text style={styles.calendarArrowText}>‹</Text>
          </Pressable>

          <Text style={[styles.calendarTitle, isPhone && styles.calendarTitlePhone]}>
            {periodTitle}
          </Text>

          <Pressable
            style={styles.calendarArrow}
            onPress={() => navigateCalendar(1)}
            accessibilityLabel="Next"
          >
            <Text style={styles.calendarArrowText}>›</Text>
          </Pressable>
        </View>

        <View style={styles.viewSwitch}>
          {(['week', 'month'] as CalendarView[]).map((view) => {
            const active = calendarView === view;
            return (
              <Pressable
                key={view}
                onPress={() => changeView(view)}
                style={[styles.viewButton, active && styles.viewButtonActive]}
                accessibilityRole="button"
                accessibilityState={{ selected: active }}
              >
                <Text style={[styles.viewButtonText, active && styles.viewButtonTextActive]}>
                  {view === 'week' ? 'Week' : 'Month'}
                </Text>
              </Pressable>
            );
          })}
        </View>
      </View>

      {calendarView === 'month' && (
        <View style={styles.monthGrid}>
          {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((day) => (
            <View key={day} style={styles.monthWeekday}>
              <Text style={styles.monthWeekdayText}>{isPhone ? day.charAt(0) : day}</Text>
            </View>
          ))}

          {monthDays.map((date) => {
            const key = dateKey(date);
            const daySchedules = scheduleByDate[key] || [];
            const isCurrentMonth = date.getMonth() === anchorDate.getMonth();
            const isSelected = key === selectedDate;
            const isToday = key === todayKey;

            return (
              <Pressable
                key={key}
                style={({ hovered }: any) => [
                  styles.monthDay,
                  isPhone && styles.monthDayPhone,
                  isDesktop && styles.monthDayDesktop,
                  !isCurrentMonth && styles.monthDayMuted,
                  hovered && styles.monthDayHover,
                  isSelected && styles.monthDaySelected,
                ]}
                onPress={() => handleSelectDate(date)}
                accessibilityLabel={`${formatLongDate(key)}, ${daySchedules.length} shift${
                  daySchedules.length === 1 ? '' : 's'
                }`}
              >
                <View style={[styles.dayNumberCircle, isToday && styles.todayCircle]}>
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

                <View style={isPhone ? styles.monthBars : styles.monthChips}>
                  {daySchedules.slice(0, 2).map((schedule) => renderShiftChip(schedule, isPhone))}
                </View>

                {daySchedules.length > 2 && !isPhone && (
                  <Text style={styles.moreShifts}>+{daySchedules.length - 2} more</Text>
                )}
              </Pressable>
            );
          })}
        </View>
      )}

      {calendarView === 'week' && (
        <View style={[styles.weekList, !isPhone && styles.weekRow]}>
          {weeklyDays.map((date) => {
            const key = dateKey(date);
            const daySchedules = scheduleByDate[key] || [];
            const isSelected = key === selectedDate;
            const isToday = key === todayKey;

            return (
              <Pressable
                key={key}
                style={[
                  styles.weekDayCard,
                  !isPhone && styles.weekDayColumn,
                  isSelected && styles.weekDaySelected,
                ]}
                onPress={() => handleSelectDate(date)}
              >
                <View style={styles.weekDayHeading}>
                  <Text style={styles.weekDayName}>
                    {date.toLocaleDateString('en-PH', { weekday: isPhone ? 'long' : 'short' })}
                  </Text>
                  <Text style={[styles.weekDayDate, isToday && styles.weekDayDateToday]}>
                    {isPhone ? formatShortDate(key) : date.getDate()}
                  </Text>
                </View>

                {daySchedules.length === 0 ? (
                  <Text style={styles.noShiftSmall}>Rest day</Text>
                ) : (
                  daySchedules.map((schedule) => {
                    const colors = shiftColors(schedule.shift_type);
                    return (
                      <View
                        key={schedule.id}
                        style={[
                          styles.weekShift,
                          { borderLeftColor: colors.strong, backgroundColor: colors.soft },
                        ]}
                      >
                        <Text style={[styles.weekShiftName, { color: colors.strong }]}>
                          {schedule.shift_type}
                        </Text>
                        <Text style={styles.weekShiftTime}>
                          {formatTime(schedule.start_time)} – {formatTime(schedule.end_time)}
                        </Text>
                        <Text style={styles.weekShiftStation} numberOfLines={2}>
                          {schedule.station_name || 'Station not set'}
                        </Text>
                      </View>
                    );
                  })
                )}
              </Pressable>
            );
          })}
        </View>
      )}

      <View style={styles.legend}>
        {SHIFT_LEGEND.map((item) => (
          <View key={item.name} style={styles.legendItem}>
            <View style={[styles.legendDot, { backgroundColor: item.strong }]} />
            <Text style={styles.legendText}>{item.name}</Text>
          </View>
        ))}
        <View style={styles.legendItem}>
          <View style={[styles.legendDot, styles.legendToday]} />
          <Text style={styles.legendText}>Today</Text>
        </View>
      </View>
    </View>
  );

  const dayPanel = (
    <View style={styles.card}>
      <Text style={styles.cardTitle}>{formatLongDate(selectedDate)}</Text>
      <Text style={styles.cardSubtitle}>
        {selectedSchedules.length === 0
          ? 'No published shift'
          : `${selectedSchedules.length} published shift${selectedSchedules.length === 1 ? '' : 's'}`}
      </Text>

      {selectedSchedules.length === 0 ? (
        <View style={styles.emptySchedule}>
          <Text style={styles.emptyScheduleText}>
            Days without a published shift are rest or unassigned days.
          </Text>
        </View>
      ) : (
        selectedSchedules.map((schedule) => {
          const colors = shiftColors(schedule.shift_type);
          return (
            <View
              key={schedule.id}
              style={[styles.selectedShift, { borderLeftColor: colors.strong }]}
            >
              <View style={[styles.shiftTag, { backgroundColor: colors.soft }]}>
                <Text style={[styles.shiftTagText, { color: colors.strong }]}>
                  {schedule.shift_type}
                </Text>
              </View>
              <Text style={styles.selectedShiftTime}>
                {formatTime(schedule.start_time)} – {formatTime(schedule.end_time)}
              </Text>
              <Text style={styles.selectedShiftInfo}>
                {schedule.station_name || 'Station not set'}
              </Text>
            </View>
          );
        })
      )}
    </View>
  );

  const exportPanel = (
    <View style={styles.card}>
      <Text style={styles.cardTitle}>Save your schedule</Text>
      <Text style={styles.cardSubtitle}>
        Exports the {calendarView === 'week' ? 'week' : 'month'} shown in the calendar.
      </Text>

      <View style={styles.exportActions}>
        {[
          { type: 'Print', icon: '⎙' },
          { type: 'PDF', icon: '▤' },
          { type: 'Excel', icon: '▦' },
        ].map((item) => (
          <Pressable
            key={item.type}
            style={({ hovered }: any) => [
              styles.exportButton,
              hovered && styles.exportButtonHover,
              exporting && styles.exportButtonDisabled,
            ]}
            disabled={exporting}
            onPress={() => handleExport(item.type)}
            accessibilityRole="button"
          >
            <Text style={styles.exportIcon}>{item.icon}</Text>
            <Text style={styles.exportText}>{item.type}</Text>
          </Pressable>
        ))}
      </View>
    </View>
  );

  const badge = (n?: number, word = 'new') => (n ? ` · ${n} ${word}` : '');

  const quickCards: {
    key: string;
    icon: string;
    title: string;
    description: string;
    action: string;
    primary: boolean;
    route: '/availability' | '/requests' | '/inquiries' | '/notifications' | '/profile';
  }[] = [
    {
      key: 'availability',
      icon: '◷',
      title: 'Availability and preferences',
      description:
        'Tell your manager when you can work. Preferences guide scheduling but staffing needs come first.',
      action: 'Update availability',
      primary: true,
      route: '/availability',
    },
    {
      key: 'requests',
      icon: '✓',
      title: 'Leave and day-off requests' + badge(summary.pending_requests, 'pending'),
      description: 'Ask for a day off or leave and see if your manager approved it.',
      action: 'Request time off',
      primary: true,
      route: '/requests',
    },
    {
      key: 'inquiries',
      icon: '?',
      title: 'Questions about your schedule',
      description: 'Send your manager a question or concern about a shift.',
      action: 'Contact your manager',
      primary: false,
      route: '/inquiries',
    },
    {
      key: 'notifications',
      icon: '✉',
      title: 'Schedule notifications' + badge(summary.unread_notifications, 'unread'),
      description: 'See newly published shifts, request decisions and replies.',
      action: 'View notifications',
      primary: false,
      route: '/notifications',
    },
  ];

  return (
    <CrewShell
      title={`Hi, ${firstName}`}
      subtitle={new Date().toLocaleDateString('en-PH', {
        weekday: 'long',
        month: 'long',
        day: 'numeric',
      })}
      crewName={crewName}
      crewRole={crew.position || 'Crew member'}
      onLogout={handleLogout}
      refreshing={refreshing}
      onRefresh={onRefresh}
    >
      {/* SUMMARY */}

      <View style={[styles.summary, isWide && styles.summaryDesktop]}>
        <View style={[styles.nextShift, isWide && styles.nextShiftDesktop]}>
          <Text style={styles.nextShiftLabel}>
            {nextShift ? 'Your next shift' : 'No upcoming shift yet'}
          </Text>

          {nextShift ? (
            <>
              <Text style={[styles.nextShiftDate, isPhone && styles.nextShiftDatePhone]}>
                {nextShift.shift_date === todayKey
                  ? 'Today'
                  : parseDate(nextShift.shift_date).toLocaleDateString('en-PH', {
                      weekday: 'long',
                      month: 'short',
                      day: 'numeric',
                    })}
              </Text>
              <Text style={styles.nextShiftTime}>
                {formatTime(nextShift.start_time)} – {formatTime(nextShift.end_time)}
              </Text>
              <View style={styles.nextShiftMeta}>
                <View style={styles.nextShiftTag}>
                  <Text style={styles.nextShiftTagText}>{nextShift.shift_type}</Text>
                </View>
                <Text style={styles.nextShiftStation}>
                  {nextShift.station_name || 'Station not set'}
                </Text>
              </View>
            </>
          ) : (
            <Text style={styles.nextShiftEmpty}>
              Your manager has not published your next schedule. Check back later.
            </Text>
          )}
        </View>

        <View style={[styles.stats, isWide && styles.statsDesktop]}>
          {[
            { icon: '◷', value: weeklyHours.toFixed(1), unit: 'hrs', label: 'Scheduled this week' },
            { icon: '▦', value: String(weeklyShifts), unit: weeklyShifts === 1 ? 'shift' : 'shifts', label: 'Assigned this week' },
            {
              icon: '↗',
              value: String(statistics.total_upcoming ?? schedules.length),
              unit: '',
              label: 'Upcoming shifts',
            },
          ].map((stat) => (
            <View key={stat.label} style={[styles.statCard, isPhone && styles.statCardPhone]}>
              {isWide && (
                <View style={styles.statIcon}>
                  <Text style={styles.statIconText}>{stat.icon}</Text>
                </View>
              )}
              <View style={styles.statBody}>
              <Text style={[styles.statNumber, isPhone && styles.statNumberPhone]}>
                {stat.value}
                {!!stat.unit && <Text style={styles.statUnit}> {stat.unit}</Text>}
              </Text>
              <Text style={styles.statLabel}>{stat.label}</Text>
              </View>
            </View>
          ))}
        </View>
      </View>

      {/* SCHEDULE */}

      <View style={styles.sectionHeading}>
        <Text style={styles.sectionTitle}>My schedule</Text>
        <Pressable onPress={() => router.push('/schedule')}>
          <Text style={styles.sectionLink}>Open full schedule</Text>
        </Pressable>
      </View>

      <View style={[styles.mainGrid, isDesktop && styles.mainGridDesktop]}>
        <View style={styles.mainColumn}>{calendarCard}</View>
        <View style={[styles.sideColumn, isDesktop && styles.sideColumnDesktop]}>
          {dayPanel}
          {exportPanel}
        </View>
      </View>

      {/* QUICK ACTIONS + PROFILE */}

      <View style={styles.sectionHeading}>
        <Text style={styles.sectionTitle}>More for you</Text>
      </View>

      <View style={styles.quickGrid}>
        {quickCards.map((card) => (
          <View
            key={card.key}
            style={[styles.card, styles.quickCard, columns === 1 && styles.quickCardFull]}
          >
            <View style={styles.quickHeading}>
              <View style={styles.quickIcon}>
                <Text style={styles.quickIconText}>{card.icon}</Text>
              </View>
              <Text style={styles.quickTitle}>{card.title}</Text>
            </View>
            <Text style={styles.quickDescription}>{card.description}</Text>
            <Pressable
              style={card.primary ? styles.primaryButton : styles.outlineButton}
              onPress={() => router.push(card.route)}
            >
              <Text style={card.primary ? styles.primaryButtonText : styles.outlineButtonText}>
                {card.action}
              </Text>
            </Pressable>
          </View>
        ))}

        <View style={[styles.card, styles.quickCard, columns === 1 && styles.quickCardFull]}>
          <View style={styles.quickHeading}>
            <View style={styles.quickIcon}>
              <Text style={styles.quickIconText}>☺</Text>
            </View>
            <Text style={styles.quickTitle}>My profile</Text>
          </View>

          <View style={styles.profileDetails}>
            {[
              ['Position', crew.position || 'Crew member'],
              ['Work status', crew.work_status || 'Active'],
              ['Email', crew.email || 'Not provided'],
              ['Contact', crew.contact || 'Not provided'],
            ].map(([label, value]) => (
              <View key={label} style={styles.profileDetail}>
                <Text style={styles.profileDetailLabel}>{label}</Text>
                <Text style={styles.profileDetailValue} numberOfLines={1}>
                  {value}
                </Text>
              </View>
            ))}
          </View>

          <Pressable style={[styles.outlineButton, { marginTop: 14 }]} onPress={() => router.push('/profile')}>
            <Text style={styles.outlineButtonText}>Profile & password</Text>
          </Pressable>
        </View>
      </View>
    </CrewShell>
  );
}

const styles = StyleSheet.create({
  center: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 24,
    backgroundColor: Brand.paper,
  },
  loadingText: {
    marginTop: 14,
    color: Brand.muted,
    fontSize: 15,
  },
  errorCard: {
    width: '100%',
    maxWidth: 420,
    backgroundColor: Brand.surface,
    borderRadius: 18,
    borderWidth: 1,
    borderColor: Brand.line,
    padding: 28,
  },
  errorTitle: {
    fontSize: 22,
    fontWeight: '800',
    color: Brand.maroon,
    marginBottom: 8,
  },
  errorText: {
    color: Brand.muted,
    fontSize: 15,
    lineHeight: 22,
    marginBottom: 22,
  },
  textButton: {
    alignItems: 'center',
    marginTop: 12,
    padding: 10,
  },
  textButtonText: {
    color: Brand.maroon,
    fontWeight: '700',
    fontSize: 15,
  },

  /* Summary */
  summary: {
    gap: 14,
    marginBottom: 32,
  },
  summaryDesktop: {
    flexDirection: 'row',
    alignItems: 'stretch',
    gap: 18,
  },
  nextShift: {
    backgroundColor: Brand.maroon,
    borderRadius: 20,
    padding: 24,
    overflow: 'hidden',
    borderBottomWidth: 6,
    borderBottomColor: Brand.mustard,
  },
  nextShiftDesktop: {
    flex: 1.1,
    padding: 28,
  },
  nextShiftLabel: {
    color: Brand.mustard,
    fontSize: 14,
    fontWeight: '700',
  },
  nextShiftDate: {
    color: '#FFFFFF',
    fontSize: 30,
    fontWeight: '900',
    letterSpacing: -0.6,
    marginTop: 8,
  },
  nextShiftDatePhone: {
    fontSize: 25,
  },
  nextShiftTime: {
    color: Brand.butter,
    fontSize: 20,
    fontWeight: '700',
    marginTop: 4,
  },
  nextShiftMeta: {
    flexDirection: 'row',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: 10,
    marginTop: 18,
  },
  nextShiftTag: {
    backgroundColor: Brand.mustard,
    borderRadius: 999,
    paddingVertical: 5,
    paddingHorizontal: 12,
  },
  nextShiftTagText: {
    color: Brand.maroonDeep,
    fontSize: 13,
    fontWeight: '800',
  },
  nextShiftStation: {
    color: 'rgba(255,255,255,0.85)',
    fontSize: 15,
  },
  nextShiftEmpty: {
    color: 'rgba(255,255,255,0.85)',
    fontSize: 15,
    lineHeight: 22,
    marginTop: 10,
  },
  stats: {
    flexDirection: 'row',
    gap: 12,
  },
  statsDesktop: {
    flex: 1.4,
    gap: 18,
  },
  statCard: {
    flex: 1,
    minWidth: 0,
    backgroundColor: Brand.surface,
    padding: 20,
    borderRadius: 18,
    borderWidth: 1,
    borderColor: Brand.line,
    justifyContent: 'space-between',
  },
  statBody: {
    marginTop: 'auto',
  },
  statIcon: {
    width: 38,
    height: 38,
    borderRadius: 10,
    backgroundColor: Brand.butter,
    alignItems: 'center',
    justifyContent: 'center',
  },
  statIconText: {
    color: Brand.maroon,
    fontSize: 18,
    fontWeight: '800',
  },
  statCardPhone: {
    padding: 14,
    borderRadius: 14,
  },
  statNumber: {
    color: Brand.maroon,
    fontSize: 34,
    fontWeight: '900',
    letterSpacing: -1,
  },
  statNumberPhone: {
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

  /* Sections */
  sectionHeading: {
    flexDirection: 'row',
    alignItems: 'baseline',
    justifyContent: 'space-between',
    marginBottom: 14,
  },
  sectionTitle: {
    color: Brand.ink,
    fontSize: 20,
    fontWeight: '800',
  },
  sectionLink: {
    color: Brand.maroon,
    fontSize: 14,
    fontWeight: '700',
  },
  mainGrid: {
    gap: 16,
    marginBottom: 32,
  },
  mainGridDesktop: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 20,
  },
  mainColumn: {
    flex: 1,
    minWidth: 0,
  },
  sideColumn: {
    gap: 16,
  },
  sideColumnDesktop: {
    width: 340,
  },
  card: {
    backgroundColor: Brand.surface,
    borderRadius: 18,
    borderWidth: 1,
    borderColor: Brand.line,
    padding: 20,
  },
  cardTitle: {
    color: Brand.ink,
    fontSize: 17,
    fontWeight: '800',
  },
  cardSubtitle: {
    color: Brand.muted,
    fontSize: 14,
    marginTop: 3,
    marginBottom: 14,
  },

  /* Calendar */
  calendarCard: {
    padding: 18,
  },
  calendarToolbar: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
    marginBottom: 16,
  },
  calendarNavigation: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
  },
  calendarArrow: {
    width: 36,
    height: 36,
    borderRadius: 10,
    backgroundColor: Brand.butter,
    justifyContent: 'center',
    alignItems: 'center',
  },
  calendarArrowText: {
    color: Brand.maroon,
    fontSize: 24,
    fontWeight: '800',
    lineHeight: 26,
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
  viewSwitch: {
    flexDirection: 'row',
    backgroundColor: '#F4ECE4',
    padding: 3,
    borderRadius: 10,
  },
  viewButton: {
    paddingVertical: 7,
    paddingHorizontal: 16,
    borderRadius: 8,
  },
  viewButtonActive: {
    backgroundColor: Brand.maroon,
  },
  viewButtonText: {
    color: Brand.muted,
    fontSize: 14,
    fontWeight: '700',
  },
  viewButtonTextActive: {
    color: '#FFFFFF',
  },
  monthGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    borderTopWidth: 1,
    borderLeftWidth: 1,
    borderColor: Brand.line,
    borderRadius: 12,
    overflow: 'hidden',
  },
  monthWeekday: {
    width: '14.2857%',
    paddingVertical: 8,
    alignItems: 'center',
    backgroundColor: '#FBF4EA',
    borderRightWidth: 1,
    borderBottomWidth: 1,
    borderColor: Brand.line,
  },
  monthWeekdayText: {
    color: Brand.maroonDeep,
    fontSize: 12,
    fontWeight: '700',
  },
  monthDay: {
    width: '14.2857%',
    minHeight: 84,
    padding: 5,
    backgroundColor: Brand.surface,
    borderRightWidth: 1,
    borderBottomWidth: 1,
    borderColor: Brand.line,
  },
  monthDayPhone: {
    minHeight: 54,
    alignItems: 'center',
    padding: 3,
  },
  monthDayDesktop: {
    minHeight: 104,
    padding: 7,
  },
  monthDayMuted: {
    backgroundColor: '#FAF8F6',
  },
  monthDayHover: {
    backgroundColor: '#FFFBEF',
  },
  monthDaySelected: {
    backgroundColor: '#FFF6D6',
    boxShadow: `inset 0 0 0 2px ${Brand.mustardDeep}`,
  },
  dayNumberCircle: {
    width: 26,
    height: 26,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 13,
    marginBottom: 4,
  },
  todayCircle: {
    backgroundColor: Brand.today,
  },
  monthDayNumber: {
    color: Brand.ink,
    fontSize: 13,
    fontWeight: '700',
  },
  mutedDayNumber: {
    color: '#BCB2B5',
  },
  todayNumber: {
    color: '#FFFFFF',
  },
  monthChips: {
    gap: 3,
  },
  monthBars: {
    flexDirection: 'row',
    gap: 3,
    marginTop: 2,
  },
  monthShiftBar: {
    width: 14,
    height: 5,
    borderRadius: 3,
  },
  monthShift: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 4,
    borderLeftWidth: 3,
    borderRadius: 5,
    paddingHorizontal: 5,
    paddingVertical: 3,
  },
  monthShiftText: {
    flexShrink: 1,
    fontSize: 11,
    fontWeight: '800',
  },
  monthShiftTime: {
    color: Brand.muted,
    fontSize: 10,
  },
  moreShifts: {
    color: Brand.maroon,
    fontSize: 11,
    fontWeight: '700',
    marginTop: 3,
  },
  weekList: {
    gap: 10,
  },
  weekRow: {
    flexDirection: 'row',
    gap: 8,
  },
  weekDayCard: {
    padding: 12,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: 12,
    backgroundColor: Brand.surface,
  },
  weekDayColumn: {
    flex: 1,
    minWidth: 0,
    minHeight: 200,
    padding: 8,
  },
  weekDaySelected: {
    borderColor: Brand.mustardDeep,
    backgroundColor: '#FFFBEF',
    borderWidth: 2,
  },
  weekDayHeading: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 8,
  },
  weekDayName: {
    color: Brand.maroon,
    fontSize: 13,
    fontWeight: '800',
  },
  weekDayDate: {
    color: Brand.muted,
    fontSize: 13,
    fontWeight: '700',
    overflow: 'hidden',
  },
  weekDayDateToday: {
    color: '#FFFFFF',
    backgroundColor: Brand.today,
    borderRadius: 10,
    paddingHorizontal: 7,
    paddingVertical: 2,
  },
  noShiftSmall: {
    color: Brand.faint,
    fontSize: 13,
  },
  weekShift: {
    borderLeftWidth: 4,
    padding: 8,
    borderRadius: 8,
    marginTop: 4,
  },
  weekShiftName: {
    fontSize: 13,
    fontWeight: '800',
  },
  weekShiftTime: {
    color: Brand.ink,
    fontSize: 12,
    marginTop: 3,
  },
  weekShiftStation: {
    color: Brand.muted,
    fontSize: 12,
    marginTop: 2,
  },
  legend: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 16,
    marginTop: 16,
  },
  legendItem: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  legendDot: {
    width: 10,
    height: 10,
    borderRadius: 3,
  },
  legendToday: {
    backgroundColor: Brand.today,
    borderRadius: 5,
  },
  legendText: {
    color: Brand.muted,
    fontSize: 13,
  },

  /* Day panel */
  emptySchedule: {
    backgroundColor: '#FAF6F1',
    borderRadius: 10,
    padding: 14,
  },
  emptyScheduleText: {
    color: Brand.muted,
    fontSize: 14,
    lineHeight: 20,
  },
  selectedShift: {
    borderLeftWidth: 4,
    borderRadius: 10,
    backgroundColor: '#FCFAF7',
    padding: 14,
    marginTop: 8,
  },
  shiftTag: {
    alignSelf: 'flex-start',
    borderRadius: 999,
    paddingVertical: 3,
    paddingHorizontal: 10,
  },
  shiftTagText: {
    fontSize: 12,
    fontWeight: '800',
  },
  selectedShiftTime: {
    color: Brand.ink,
    fontSize: 18,
    fontWeight: '800',
    marginTop: 8,
  },
  selectedShiftInfo: {
    color: Brand.muted,
    fontSize: 14,
    marginTop: 3,
  },

  /* Export */
  exportActions: {
    flexDirection: 'row',
    gap: 8,
  },
  exportButton: {
    flex: 1,
    minHeight: 64,
    borderWidth: 1.5,
    borderColor: Brand.line,
    backgroundColor: Brand.surface,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  exportButtonHover: {
    borderColor: Brand.mustardDeep,
    backgroundColor: '#FFFBEF',
  },
  exportButtonDisabled: {
    opacity: 0.5,
  },
  exportIcon: {
    color: Brand.maroon,
    fontSize: 20,
  },
  exportText: {
    color: Brand.maroonDeep,
    fontSize: 13,
    fontWeight: '700',
    marginTop: 3,
  },

  /* Quick cards */
  quickGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 16,
  },
  quickCard: {
    flexBasis: 320,
    flexGrow: 1,
    minWidth: 0,
  },
  quickCardFull: {
    flexBasis: '100%',
  },
  quickHeading: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    marginBottom: 10,
  },
  quickIcon: {
    width: 38,
    height: 38,
    backgroundColor: Brand.butter,
    borderRadius: 10,
    alignItems: 'center',
    justifyContent: 'center',
  },
  quickIconText: {
    color: Brand.maroon,
    fontSize: 18,
    fontWeight: '900',
  },
  quickTitle: {
    flex: 1,
    color: Brand.ink,
    fontSize: 16,
    fontWeight: '800',
  },
  quickDescription: {
    color: Brand.muted,
    fontSize: 14,
    lineHeight: 21,
    marginBottom: 16,
    flexGrow: 1,
  },
  primaryButton: {
    backgroundColor: Brand.maroon,
    borderRadius: 10,
    paddingVertical: 12,
    paddingHorizontal: 16,
    alignItems: 'center',
  },
  primaryButtonText: {
    color: '#FFFFFF',
    fontSize: 14,
    fontWeight: '800',
  },
  outlineButton: {
    borderWidth: 1.5,
    borderColor: Brand.maroon,
    borderRadius: 10,
    paddingVertical: 11,
    paddingHorizontal: 16,
    alignItems: 'center',
  },
  outlineButtonText: {
    color: Brand.maroon,
    fontSize: 14,
    fontWeight: '800',
  },
  profileDetails: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
  },
  profileDetail: {
    flexBasis: '45%',
    flexGrow: 1,
    minWidth: 0,
    backgroundColor: '#FAF6F1',
    borderRadius: 10,
    padding: 12,
  },
  profileDetailLabel: {
    color: Brand.muted,
    fontSize: 12,
    marginBottom: 3,
  },
  profileDetailValue: {
    color: Brand.ink,
    fontSize: 14,
    fontWeight: '700',
  },
});
