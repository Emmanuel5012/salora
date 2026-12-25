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
      'completed' => ('Completed', SaloraColors.blue),
      'declined' => ('The hospital could not take this booking', SaloraColors.coral),
      'cancelled' => ('Cancelled', SaloraColors.coral),
      'expired' => ('Closed: not completed in time', SaloraColors.coral),
      'no_show' => ('Missed', SaloraColors.coral),
      _ => (sentence(status), SaloraColors.blue),
    };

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
