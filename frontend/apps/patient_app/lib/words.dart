import 'package:flutter/material.dart';
import 'package:salora_core/theme.dart';

import 'models.dart';

// Dates are always shown in Nigerian time (UTC+1, no summer time), whatever the phone is set to: that is when the person must be at the hospital.

const _days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const _months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/// The wall clock in Nigeria, held in a UTC DateTime. A plain date ("2026-12-25") stays that date.
DateTime lagos(String iso) => iso.length == 10 ? DateTime.parse('${iso}T00:00:00Z') : DateTime.parse(iso).toUtc().add(const Duration(hours: 1));

String longDay(DateTime d) => '${_days[d.weekday - 1]}, ${d.day} ${_months[d.month - 1]}';
String shortDay(DateTime d) => '${_days[d.weekday - 1].substring(0, 3)}, ${d.day} ${_months[d.month - 1].substring(0, 3)}';
String shortMonth(DateTime d) => _months[d.month - 1].substring(0, 3);
String shortWeekday(DateTime d) => _days[d.weekday - 1].substring(0, 3);
String fullDate(String iso) => '${lagos(iso).day} ${_months[lagos(iso).month - 1]} ${lagos(iso).year}';
String clock(String iso) => '${lagos(iso).hour}:${lagos(iso).minute.toString().padLeft(2, '0')}';
String whenText(String? iso) => iso == null ? 'Time not set' : '${longDay(lagos(iso))} at ${clock(iso)}';

/// Open times grouped by day, in order.
Map<DateTime, List<Slot>> byDay(List<Slot> slots) {
  final days = <DateTime, List<Slot>>{};
  for (final s in slots) {
    final d = lagos(s.startsAt);
    days.putIfAbsent(DateTime.utc(d.year, d.month, d.day), () => []).add(s);
  }
  return days;
}

(String, Color) visitStatus(String status) => switch (status) {
      'unpaid' => ('Waiting for your payment', SaloraColors.amber),
      'new' || 'requested' => ('Waiting for the hospital to confirm', SaloraColors.amber),
      'confirmed' => ('Confirmed', SaloraColors.green),
      'checked_in' => ('You have arrived', SaloraColors.green),
      'in_progress' => ('In progress', SaloraColors.green),
      'completed' => ('Completed', SaloraColors.info),
      'declined' => ('The hospital could not take this booking', SaloraColors.red),
      'cancelled' => ('Cancelled', SaloraColors.red),
      'expired' => ('Closed: not completed in time', SaloraColors.red),
      'no_show' => ('Missed', SaloraColors.red),
      _ => (sentence(status), SaloraColors.info),
    };

enum StepIs { done, now, todo, stopped }

typedef BookingStep = ({String label, StepIs state});

extension StepWords on BookingStep {
  String get said => switch (state) { StepIs.done => 'done', StepIs.now => 'now', StepIs.todo => 'still to come', StepIs.stopped => 'stopped' };
}

/// How far a booking has got (the website's visitSteps). One that will not go ahead says so instead of showing later steps.
List<BookingStep> visitSteps(String status, {required bool paysOnline}) {
  if (const {'declined', 'cancelled', 'expired', 'no_show'}.contains(status)) return [(label: 'Booked', state: StepIs.done), (label: status == 'no_show' ? 'Missed' : 'Not going ahead', state: StepIs.stopped)];
  final labels = ['Booked', if (paysOnline) 'Paid', 'Confirmed', 'Your visit'];
  final now = switch (status) { 'unpaid' => 1, 'new' || 'requested' => labels.length - 2, 'completed' => labels.length, _ => labels.length - 1 };
  return [for (final (n, l) in labels.indexed) (label: l, state: n < now ? StepIs.done : n == now ? StepIs.now : StepIs.todo)];
}

/// What became of a prescription, in a patient's words (the website's prescriptionStatus).
(String, Color) prescriptionStatus(String status) => switch (status) {
      'issued' => ('Written by your doctor', SaloraColors.info),
      'verified' => ('Checked by the pharmacy', SaloraColors.info),
      'completed' => ('Given out by the pharmacy', SaloraColors.green),
      'rejected' => ('Not accepted by the pharmacy: ask your doctor', SaloraColors.amber),
      'expired' => ('Out of date: ask your doctor for a new one', SaloraColors.red),
      'cancelled' => ('Cancelled: do not use it', SaloraColors.red),
      _ => (sentence(status), SaloraColors.info),
    };

/// Part of the day, for finding a time quickly.
String partOfDay(String iso) => switch (lagos(iso).hour) { < 12 => 'Morning', < 17 => 'Afternoon', _ => 'Evening' };

const _over = {'completed', 'declined', 'cancelled', 'expired', 'no_show'};

/// Over, or begun so long ago that the next one matters more. Four hours leaves room for a long wait at the hospital.
bool isOver(Visit v, [DateTime? now]) => _over.contains(v.status) || (v.startsAt != null && DateTime.parse(v.startsAt!).add(const Duration(hours: 4)).isBefore(now ?? DateTime.now()));

/// What is still to come, the nearest first.
List<Visit> comingUp(List<Visit> visits) => visits.where((v) => !isOver(v)).toList()..sort((a, b) => (a.startsAt ?? '9').compareTo(b.startsAt ?? '9'));

String typeLabel(String t) => const {'diagnostic': 'Diagnostic centre', 'dental': 'Dental clinic', 'other': 'Health facility'}[t] ?? sentence(t);

/// The words the website uses. It is always what the pharmacy last reported, never a promise.
(String, Color) stock(String availability) => switch (availability) {
      'in_stock' => ('Reported in stock', SaloraColors.green),
      'low' => ('Reported low', SaloraColors.amber),
      _ => ('Reported out of stock', SaloraColors.red),
    };

String howLongAgo(String iso, [DateTime? now]) {
  final m = (now ?? DateTime.now()).toUtc().difference(DateTime.parse(iso).toUtc()).inMinutes;
  if (m < 2) return 'just now';
  if (m < 60) return '$m minutes ago';
  final h = (m / 60).round();
  return h < 48 ? '$h ${h == 1 ? 'hour' : 'hours'} ago' : '${(h / 24).round()} days ago';
}

String? turnaround(int? hours) {
  if (hours == null || hours <= 0) return null;
  final (n, unit) = hours < 24 ? (hours, 'hour') : ((hours / 24).round(), 'day');
  return 'Results in about $n $unit${n == 1 ? '' : 's'}';
}

/// What a listing says about today, in Nigeria, or null when it says nothing.
String? hoursToday(List<({String day, String hours})> week, [DateTime? now]) => week.where((d) => isToday(d.day, now)).firstOrNull?.hours;

bool isToday(String day, [DateTime? now]) => day == _days[(now ?? DateTime.now()).toUtc().add(const Duration(hours: 1)).weekday - 1];

/// "mon": "08:00-17:00" -> Monday, in the order of the week.
List<({String day, String hours})> openingWeek(Object? raw) => [
      if (raw is Map)
        for (final d in _days)
          for (final e in raw.entries)
            if (e.value != null && '${e.key}'.length >= 3 && d.toLowerCase().startsWith('${e.key}'.toLowerCase())) (day: d, hours: '${e.value}'),
    ];

String paymentText(String? status) => switch (status) {
      'unpaid' => 'Not paid yet',
      'paid' => 'Paid',
      'refund_due' => 'The hospital owes you this money back. They return it to you themselves: call them if it does not arrive.',
      'refunded' => 'The hospital recorded that your money was returned.',
      'checking' => 'Your payment needs to be checked by a person. Please call the hospital with your reference. Do not pay again.',
      _ => 'Pay at the hospital',
    };

// ---------------------------------------------------------------- the same rules the API applies, so mistakes are explained before anything is sent

String? nigerianMobile(String raw) {
  var d = raw.replaceAll(RegExp(r'[\s\-()]+'), '');
  if (d.startsWith('+234')) {
    d = '0${d.substring(4)}';
  } else if (d.startsWith('234') && d.length == 13) {
    d = '0${d.substring(3)}';
  }
  return RegExp(r'^0[789][01]\d{8}$').hasMatch(d) ? d : null;
}

String? nameProblem(String? v) => (v ?? '').trim().length < 2 ? 'Enter the name as it is on your ID.' : null;
String? emailProblem(String? v) => RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$').hasMatch((v ?? '').trim()) ? null : 'Enter your email address, for example ada@example.com.';
String? phoneProblem(String? v) => nigerianMobile(v ?? '') == null ? 'Enter a Nigerian mobile number, for example 0803 123 4567.' : null;
String? passwordProblem(String? v) =>
    (v ?? '').length >= 10 && RegExp(r'\p{L}', unicode: true).hasMatch(v!) && RegExp(r'\d').hasMatch(v) ? null : 'Use at least 10 characters, with letters and at least one number.';

/// The youngest date of birth allowed: 18 years ago today, in Nigeria.
DateTime latestBirthDate([DateTime? now]) {
  final d = (now ?? DateTime.now()).toUtc().add(const Duration(hours: 1));
  return DateTime(d.year - 18, d.month, d.day);
}
