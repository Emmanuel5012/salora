import 'package:flutter/material.dart';

import '../../core/session.dart';
import '../../core/theme.dart';
import '../../l10n/app_localizations.dart';
import '../appointments/appointment_list_screen.dart';
import '../billing/invoice_list_screen.dart';
import '../devices/device_screen.dart';
import '../emergency/emergency_repository.dart' show worksInEmergency;
import '../emergency/emergency_screens.dart';
import '../imaging/imaging_offers_screen.dart';
import '../imaging/imaging_repository.dart' show asksForImaging, readsImaging, worksInImaging;
import '../imaging/imaging_screens.dart';
import '../inventory/inventory_repository.dart' show seesStock;
import '../inventory/inventory_screen.dart';
import '../lab/critical_results_screen.dart';
import '../lab/lab_request_screen.dart' show worksInLab;
import '../lab/lab_worklist_screen.dart';
import '../patients/patient_search_screen.dart';
import '../pharmacy/pharmacy_queue_screen.dart';
import '../queues/queue_list_screen.dart';
import '../records/records_screens.dart';
import '../reports/report_repository.dart' show seesReports;
import '../reports/reports_screen.dart';
import '../staff/my_work_screen.dart';
import '../staff/staff_repository.dart' show managesStaff;
import '../staff/staff_screen.dart';
import '../theatre/rooms_screen.dart';
import '../theatre/theatre_repository.dart' show setsUpTheatre, worksInTheatre;
import '../theatre/theatre_screen.dart';
import '../wards/ward_board_screen.dart';
import '../wards/ward_repository.dart' show seesWards;

/// A part of the app someone can go to: an entry on the phone's home screen and in the computer's menu.
class Place {
  const Place(this.id, this.icon, this.tone, this.title, this.hint, this.open);

  final String id;
  final IconData icon;
  final Color tone;
  final String title, hint;
  final Widget Function() open;
}

/// The department of the hospital's plan a place belongs to.
const _module = {
  'patients': 'patients', 'appointments': 'scheduling', 'queues': 'scheduling', 'wards': 'admissions', 'laboratory': 'laboratory', 'radiology': 'radiology', 'emergency': 'emergency', 'theatre': 'theatre', 'critical': 'laboratory', 'pharmacy': 'pharmacy', //
  'referrals': 'clinical', 'billing': 'finance', 'sales': 'pharmacy', 'insurance': 'insurance', 'inventory': 'inventory', 'phones': 'sync', 'staff': 'hr', 'mywork': 'hr',
};

/// Only what this person may use and this hospital has, in groups. The server enforces the same rules; this just avoids showing dead ends.
List<(String, List<Place>)> placesFor(Session session, AppLocalizations words) => [for (final (title, places) in _places(session, words)) (title, [for (final p in places) if (_module[p.id] == null || session.has(_module[p.id]!)) p])];

List<(String, List<Place>)> _places(Session session, AppLocalizations words) => [
      (words.sectionCare, [
        if (session.can('patients.view')) Place('patients', Icons.people_alt_outlined, SaloraColors.brand, words.patients, words.patientsHint, () => const PatientSearchScreen()),
        if (session.can('appointments.view')) Place('appointments', Icons.event_available_outlined, SaloraColors.info, words.appointments, words.appointmentsHint, () => const AppointmentListScreen()),
        if (session.can('appointments.view')) Place('queues', Icons.format_list_numbered, SaloraColors.accent, words.queues, words.queuesHint, () => const QueueListScreen()),
        if (worksInEmergency(session)) Place('emergency', Icons.emergency_outlined, SaloraColors.red, words.emergency, words.emergencyHint, () => const EmergencyScreen()),
        if (seesWards(session)) Place('wards', Icons.bed_outlined, SaloraColors.brand, words.wards, words.wardsHint, () => const WardBoardScreen()),
        if (worksInTheatre(session))
          Place('theatre', Icons.healing_outlined, SaloraColors.accent, words.theatre, words.theatreHint, () => const TheatreScreen())
        else if (setsUpTheatre(session))
          Place('theatre', Icons.healing_outlined, SaloraColors.accent, words.theatre, words.theatreHint, () => const RoomsScreen()),
        if (worksInLab(session)) Place('laboratory', Icons.science_outlined, SaloraColors.info, words.laboratory, words.laboratoryHint, () => const LabWorklistScreen()),
        if (worksInImaging(session) || (asksForImaging(session) && readsImaging(session)))
          Place('radiology', Icons.sensor_occupied_outlined, SaloraColors.accent, words.radiology, words.radiologyHint, () => const ImagingScreen())
        else if (session.can('imaging-services.manage'))
          Place('radiology', Icons.sensor_occupied_outlined, SaloraColors.accent, words.radiology, words.radiologyHint, () => const ImagingOffersScreen()),
        if (session.can('critical-results.acknowledge')) Place('critical', Icons.warning_amber_rounded, SaloraColors.red, words.criticalResults, words.criticalResultsHint, () => const CriticalResultsScreen()),
        if (session.can('prescriptions.dispense')) Place('pharmacy', Icons.local_pharmacy_outlined, SaloraColors.green, words.pharmacy, words.pharmacyHint, () => const PharmacyQueueScreen()),
        if (session.can('referrals.manage')) Place('referrals', Icons.forward_to_inbox_outlined, SaloraColors.info, words.referrals, words.referralsHint, () => const ReferralListScreen()),
      ]),
      (words.sectionMoney, [
        if (session.can('billing.view')) Place('billing', Icons.receipt_long_outlined, SaloraColors.accent, words.billing, words.billingHint, () => const InvoiceListScreen()),
        if (session.can('pharmacy.manage')) Place('sales', Icons.point_of_sale_outlined, SaloraColors.amber, words.counterSales, words.counterSalesHint, () => const SalesListScreen()),
        if (session.can('insurance.manage')) Place('insurance', Icons.health_and_safety_outlined, SaloraColors.brand, words.insurance, words.insuranceHint, () => const InsuranceScreen()),
      ]),
      (words.sectionHospital, [
        if (seesStock(session)) Place('inventory', Icons.inventory_2_outlined, SaloraColors.amber, words.inventory, words.inventoryHint, () => const InventoryScreen()),
        if (managesStaff(session)) Place('staff', Icons.badge_outlined, SaloraColors.brand, words.staff, words.staffHint, () => const StaffScreen()),
        if (seesReports(session)) Place('reports', Icons.insights_outlined, SaloraColors.info, words.reports, words.reportsHint, () => const ReportsScreen()),
      ]),
      (words.sectionPhones, [
        if (session.can('sync.devices.manage')) Place('phones', Icons.phonelink_lock_outlined, SaloraColors.accent, words.phones, words.phonesHint, () => const DeviceScreen()),
      ]),
      (words.sectionYou, [
        Place('mywork', Icons.work_history_outlined, SaloraColors.green, words.myWork, words.myWorkHint, () => const MyWorkScreen()),
      ]),
    ];
