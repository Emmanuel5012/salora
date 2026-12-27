import 'dart:convert' as convert;

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/app.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/core/theme.dart';
import 'package:salora_staff/features/appointments/appointment_list_screen.dart';
import 'package:salora_staff/features/appointments/book_appointment_screen.dart';
import 'package:salora_staff/features/appointments/online_booking_repository.dart';
import 'package:salora_staff/features/appointments/online_bookings_screen.dart';
import 'package:salora_staff/features/auth/login_screen.dart';
import 'package:salora_staff/features/auth/mfa_screen.dart';
import 'package:salora_staff/features/auth/organization_screen.dart';
import 'package:salora_staff/features/auth/password_screens.dart';
import 'package:salora_staff/features/billing/invoice_list_screen.dart';
import 'package:salora_staff/features/billing/invoice_screen.dart';
import 'package:salora_staff/features/devices/device_screen.dart';
import 'package:salora_staff/features/encounters/encounter_list_screen.dart';
import 'package:salora_staff/features/encounters/encounter_screen.dart';
import 'package:salora_staff/features/encounters/note_screen.dart';
import 'package:salora_staff/features/home/dashboard.dart';
import 'package:salora_staff/features/emergency/arrive_screen.dart';
import 'package:salora_staff/features/emergency/emergency_repository.dart';
import 'package:salora_staff/features/emergency/emergency_screens.dart';
import 'package:salora_staff/features/emergency/emergency_visit_screen.dart';
import 'package:salora_staff/features/emergency/leave_screen.dart';
import 'package:salora_staff/features/emergency/resuscitation_screen.dart';
import 'package:salora_staff/features/emergency/triage_screen.dart';
import 'package:salora_staff/features/home/home_screen.dart';
import 'package:salora_staff/features/imaging/ask_imaging_screen.dart';
import 'package:salora_staff/features/imaging/imaging_offers_screen.dart';
import 'package:salora_staff/features/imaging/imaging_pictures.dart';
import 'package:salora_staff/features/imaging/imaging_report_screen.dart';
import 'package:salora_staff/features/imaging/imaging_repository.dart';
import 'package:salora_staff/features/imaging/imaging_request_screen.dart';
import 'package:salora_staff/features/imaging/imaging_screens.dart';
import 'package:salora_staff/features/inventory/buying.dart';
import 'package:salora_staff/features/inventory/inventory_repository.dart';
import 'package:salora_staff/features/inventory/inventory_screen.dart';
import 'package:salora_staff/features/inventory/item_screen.dart';
import 'package:salora_staff/features/inventory/receive_screen.dart';
import 'package:salora_staff/features/lab/critical_results_screen.dart';
import 'package:salora_staff/features/lab/lab_culture_screen.dart';
import 'package:salora_staff/features/lab/lab_qc_screen.dart';
import 'package:salora_staff/features/lab/lab_repository.dart';
import 'package:salora_staff/features/lab/lab_request_screen.dart';
import 'package:salora_staff/features/lab/lab_screens.dart';
import 'package:salora_staff/features/lab/lab_worklist_screen.dart';
import 'package:salora_staff/features/offline/offline_register_screen.dart';
import 'package:salora_staff/features/offline/offline_screen.dart';
import 'package:salora_staff/features/offline/offline_vitals_screen.dart';
import 'package:salora_staff/features/offline/outbox_screen.dart';
import 'package:salora_staff/features/nursing/handovers.dart';
import 'package:salora_staff/features/nursing/medicines.dart';
import 'package:salora_staff/features/nursing/nursing_repository.dart';
import 'package:salora_staff/features/nursing/rounds.dart';
import 'package:salora_staff/features/patients/patient_app_screen.dart';
import 'package:salora_staff/features/staff/appraisal_screen.dart';
import 'package:salora_staff/features/reports/reports_screen.dart';
import 'package:salora_staff/features/staff/my_work_screen.dart';
import 'package:salora_staff/features/staff/person_screen.dart';
import 'package:salora_staff/features/staff/staff_repository.dart' show Appraisal;
import 'package:salora_staff/features/staff/staff_screen.dart';
import 'package:salora_staff/features/theatre/anaesthesia_screen.dart';
import 'package:salora_staff/features/theatre/checklist_screen.dart';
import 'package:salora_staff/features/theatre/implant_screens.dart';
import 'package:salora_staff/features/theatre/operation_screen.dart';
import 'package:salora_staff/features/theatre/plan_screen.dart';
import 'package:salora_staff/features/theatre/recovery_screen.dart';
import 'package:salora_staff/features/theatre/rooms_screen.dart';
import 'package:salora_staff/features/theatre/theatre_repository.dart';
import 'package:salora_staff/features/theatre/theatre_screen.dart';
import 'package:salora_staff/features/patients/patient_detail_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/patients/patient_search_screen.dart';
import 'package:salora_staff/features/patients/register_patient_screen.dart';
import 'package:salora_staff/features/pharmacy/dispense_screen.dart';
import 'package:salora_staff/features/pharmacy/pharmacy_queue_screen.dart';
import 'package:salora_staff/features/pharmacy/pharmacy_repository.dart';
import 'package:salora_staff/features/pharmacy/prescription_screen.dart';
import 'package:salora_staff/features/prescribing/order_screen.dart';
import 'package:salora_staff/features/prescribing/prescribe_screen.dart';
import 'package:salora_staff/features/prescribing/prescribing_repository.dart';
import 'package:salora_staff/features/queues/queue_board_screen.dart';
import 'package:salora_staff/features/queues/queue_list_screen.dart';
import 'package:salora_staff/features/queues/queue_repository.dart';
import 'package:salora_staff/features/records/document_screen.dart';
import 'package:salora_staff/features/records/records_screens.dart';
import 'package:salora_staff/features/vitals/vitals_screen.dart';
import 'package:salora_staff/features/wards/stay_forms.dart';
import 'package:salora_staff/features/wards/stay_screen.dart';
import 'package:salora_staff/features/wards/ward_board_screen.dart';
import 'package:salora_staff/features/wards/ward_repository.dart';
import 'package:salora_staff/offline/offline_manager.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

/// Every screen of the app with invented data in it, for the layout checks.
const permissions = [
  'patients.view', 'patients.register', 'patients.update', 'patient-history.view', 'appointments.view', 'appointments.manage', 'queues.manage', 'vitals.record', 'clinical-notes.view', 'clinical-notes.write', 'clinical-notes.sign',
  'nursing.manage', 'encounters.manage', 'lab-results.view', 'lab-results.release', 'prescriptions.view', 'prescriptions.write', 'prescriptions.dispense', 'inventory.view', 'billing.view', 'billing.manage', 'payments.take', 'pharmacy.manage', 'insurance.manage', 'referrals.manage', 'sync.devices.manage',
  'critical-results.acknowledge', 'lab-results.enter', 'lab-results.verify', 'lab-samples.collect', 'lab-samples.manage', 'lab-requests.create', 'lab-qc.manage', 'emergency.manage', 'admissions.manage', 'finance.reports', 'reports.view', 'facilities.manage',
  'inventory.manage', 'inventory.adjust', 'procurement.manage', 'procurement.approve',
  'radiology.manage', 'radiology.report', 'imaging-services.manage', 'imaging-requests.create', 'imaging-results.view',
  'hr.manage', 'reports.view',
  'theatre.manage',
];

const _worker = {'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'job_title': 'Senior nurse, female medical ward', 'facility_id': 'f1', 'facility_name': 'Main hospital, Victoria Island', 'status': 'planned'};
final _shifts = [
  {..._worker, 'id': 's1', 'kind': 'day', 'starts_at': '2027-03-02T07:00:00Z', 'ends_at': '2027-03-02T15:00:00Z', 'on_leave': false, 'in_at': '2027-03-02T06:52:00Z'},
  {..._worker, 'id': 's2', 'membership_id': 'm2', 'name': 'Bola Ade', 'kind': 'day', 'starts_at': '2027-03-02T06:00:00Z', 'ends_at': '2027-03-02T14:00:00Z', 'on_leave': false},
  {..._worker, 'id': 's3', 'membership_id': 'm2', 'name': 'Bola Ade', 'kind': 'night', 'starts_at': '2027-03-04T19:00:00Z', 'ends_at': '2027-03-05T07:00:00Z', 'on_leave': true},
  {..._worker, 'id': 's4', 'kind': 'on_call', 'starts_at': '2027-03-06T08:00:00Z', 'ends_at': '2027-03-07T08:00:00Z', 'on_leave': false},
];
final _people = [
  {..._worker, 'roles': ['Nurse', 'Nursing supervisor'], 'has_profile': true, 'employment_type': 'permanent', 'department': 'Internal medicine', 'hired_on': '2022-05-01', 'licence_body': 'NMCN', 'licence_number': 'INVENTED-1', 'licence_expires_on': '2027-02-18', 'licence_expired': true, 'licence_ends_soon': false, 'facilities': [{'id': 'f1', 'name': 'Main hospital, Victoria Island'}], 'here_since': '2027-03-02T06:52:00Z', 'is_you': false},
  {'membership_id': 'm2', 'name': 'Bola Ade', 'roles': ['Doctor'], 'has_profile': false, 'licence_expired': false, 'licence_ends_soon': false, 'facilities': [{'id': 'f1', 'name': 'Main hospital, Victoria Island'}], 'is_you': true},
];
final _leaves = [
  for (final (i, status) in ['requested', 'approved', 'rejected', 'cancelled'].indexed)
    {'id': 'l$i', 'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'type': 'annual', 'starts_on': '2027-03-0${8 + i ~/ 2}', 'ends_on': '2027-03-2$i', 'reason': 'My sister is getting married in Ibadan', 'status': status, 'working_days': 8, 'clashing_shifts': 2, 'mine': false, 'allowance': status == 'requested' ? {'allowed': 20, 'approved': 5, 'pending': 8, 'remaining': 7} : null, if (status == 'rejected') 'decision_note': 'Two others of the ward are already away in this week', if (status != 'requested') 'decided_by_name': 'Hawa Invented'},
];
final _appraisals = [
  for (final status in ['draft', 'submitted', 'acknowledged'])
    {'id': 'ap-$status', 'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'period_start': '2026-01-01', 'period_end': '2026-12-31', 'appraiser_name': 'Hawa Invented', 'ratings': {'Teamwork': 5, 'Reliability': 4}, 'overall': 4.5, 'strengths': 'Calm when the ward is full, and explains things well to families', 'improvement_areas': 'Handing over in writing', 'goals': 'Lead a shift on their own by June', 'status': status, if (status == 'acknowledged') 'staff_comment': 'Agreed'},
];
const _certificates = [
  {'id': 't1', 'course_id': 'c1', 'course': 'Basic life support for ward staff', 'completed_on': '2024-01-10', 'expires_on': '2026-01-10', 'status': 'expired'},
  {'id': 't2', 'course_id': 'c2', 'course': 'Fire safety', 'completed_on': '2026-04-10', 'expires_on': '2027-04-10', 'status': 'expiring'},
];
const _allowances = {'year': 2027, 'balances': {'annual': {'allowed': 20, 'approved': 5, 'pending': 8, 'remaining': 7}, 'sick': {'allowed': 10, 'approved': 0, 'pending': 0, 'remaining': 10}}};

final patient = PatientSummary(id: 'p1', mrn: 'MRN-0000001', name: 'Oluwadamilola Adeyemi-Okonkwo', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');
final _now = DateTime(2027, 3, 2, 8);
const _who = {'id': 'p1', 'mrn': 'MRN-0000001', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'date_of_birth': '1990-05-17', 'sex': 'female'};

Map<String, dynamic> _appt(String id, String status, int hour) => {'id': id, 'patient_id': 'p1', 'facility_id': 'f1', 'type': 'scheduled', 'status': status, 'reason': 'Review of blood pressure', 'starts_at': DateTime(2027, 3, 2, hour).toUtc().toIso8601String(), 'ends_at': DateTime(2027, 3, 2, hour, 30).toUtc().toIso8601String(), 'patient': _who};
Map<String, dynamic> _entry(int n, String status, String priority) => {'id': 'e$n', 'queue_id': 'q1', 'patient_id': 'p$n', 'ticket_number': n, 'priority': priority, 'status': status, 'patient': _who};
Map<String, dynamic> _invoice(String status, {int paid = 0}) => {
      'id': 'inv1', 'facility_id': 'f1', 'patient_id': 'p1', 'number': status == 'draft' ? null : 'INV-0001', 'status': status, 'subtotal_minor': 125000000, 'discount_minor': 5000000, 'discount_reason': 'Staff family', 'total_minor': 120000000, 'paid_minor': paid, 'insurer_minor': 0, 'balance_minor': 120000000 - paid,
      'payment_status': paid == 0 ? 'unpaid' : 'partial', 'patient': _who,
      'items': [for (final (i, d) in ['General consultation', 'Chest X-ray, two views'].indexed) {'id': 'l$i', 'description': d, 'quantity': 1, 'unit_price_minor': 62500000, 'line_total_minor': 62500000}],
      'payments': [if (paid > 0) {'receipt_number': 'RCT-9', 'method': 'bank_transfer', 'amount_minor': paid, 'received_at': '2027-03-02T07:40:00Z', 'reference': 'TRF-112233'}],
    };
Map<String, dynamic> _rx(String status) => {
      'id': 'rx1', 'patient_id': 'p1', 'status': status, 'dispensing_facility_id': 'f1', 'patient': _who,
      'items': [for (final (id, n) in [('i1', 'Paracetamol 500mg'), ('i2', 'Morphine 10mg'), ('i3', 'Cough syrup')]) {'id': id, 'prescription_id': 'rx1', 'medication_id': null, 'medication_name': n, 'dose': '1 tablet', 'route': 'oral', 'frequency': 'twice daily', 'duration_days': 5, 'quantity': 10, 'instructions': 'After food'}],
      'item_state': [for (final (id, mapped, controlled) in [('i1', true, false), ('i2', true, true), ('i3', status != 'issued', false)]) {'id': id, 'mapped': mapped, 'is_controlled': controlled, 'dispensed': 0, 'remaining': 10, 'medication': mapped ? {'id': 'm$id', 'generic_name': 'Medicine', 'brand_name': null, 'form': 'tablet', 'strength': '500 mg'} : null}],
      'warnings': [for (final (type, words) in [('allergy', 'Recorded allergy matches penicillin'), ('interaction', 'Increases drowsiness'), ('unmapped_medication', 'Cough syrup is not linked')]) {'type': type, 'severity': 'major', 'detail': words, 'needs_override': type == 'allergy', 'needs_acknowledgement': true}],
    };
/// A request for an X-ray or a scan at one step of the way.
Map<String, dynamic> _scan(String id, String? needs, {String priority = 'routine', String status = 'performed', Map<String, dynamic>? report, List<String> may = const []}) => {
      'id': id, 'patient_id': 'p1', 'facility_id': 'f1', 'service_name': 'Ultrasound of the abdomen and pelvis', 'priority': priority, 'status': status, 'needs': needs, 'created_at': '2027-03-01T08:00:00Z',
      'scheduled_at': needs == 'examine' ? '2027-03-03T09:00:00Z' : null, 'patient': _who, 'asked_by': 'Chukwuemeka Nwachukwu-Eze', 'reporter': needs == 'sign' ? 'Oluwadamilola Adeyemi-Okonkwo' : null, 'my_report': false,
      'modality': 'ct', 'body_part': 'abdomen', 'clinical_indication': 'Pain under the right ribs after meals for two weeks. Are there gallstones, and is the bile duct wider than usual?',
      'preparation': 'Nothing to eat for six hours before. Water is allowed.', 'pregnancy_matters': true, 'pregnancy_checked': id != 'im1', 'cancel_reason': null,
      'study': needs == 'examine' ? null : {'id': 'sy1', 'performed_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'started_at': '2027-03-02T06:00:00Z', 'completed_at': '2027-03-02T06:30:00Z', 'technique_notes': 'Lying on the left side, with contrast.'},
      'files': [if (needs != 'examine') for (final (f, n, m) in [('x1', 'Upper abdomen, seen from the front, first series.png', 'image/png'), ('x2', 'Whole series.dcm', 'application/dicom')]) {'id': f, 'original_name': n, 'mime': m, 'size_bytes': 18874368, 'uploaded_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'created_at': '2027-03-02T06:20:00Z'}],
      'report': report, 'allowed': {for (final m in may) m: true},
    };
const _finding = {'findings': 'Several stones up to 8 mm in the gallbladder, whose wall is not thickened. The bile duct measures 4 mm. Liver, pancreas, spleen and both kidneys look normal.', 'impression': 'Gallstones without a sign of inflammation.'};
Map<String, dynamic> _emergency(String id, String status, {String? colour, List<String> may = const [], Map<String, dynamic> more = const {}}) => {
      'id': id, 'number': 'ED-20270302-0001', 'facility_id': 'f1', 'patient_id': 'p1', 'patient': _who, 'arrival_mode': 'referral', 'complaint': 'Pain in the chest since this morning, worse when breathing in', 'status': status, 'triage_category': colour, 'arrived_at': '2027-03-02T05:10:00Z', //
      'registered_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'resuscitations': 0, 'allowed': {for (final m in may) m: true},
      'assessments': [for (final c in ['orange', if (colour != null) colour]) {'category': c, 'findings': 'Pale and sweating, answers in short sentences, oxygen 91 percent', 'assessed_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'assessed_at': '2027-03-02T05:20:00Z'}], ...more,
    };
final _emergencies = [
  _emergency('em1', 'waiting_triage', may: ['triage', 'identify', 'resuscitate', 'leave', 'die'], more: {'patient_id': null, 'patient': null, 'temp_label': 'Woman, about forty, blue dress, brought in from the market', 'assessments': []}),
  _emergency('em2', 'waiting', colour: 'yellow', may: ['triage', 'treat', 'record', 'resuscitate', 'leave', 'die']),
  _emergency('em3', 'in_treatment', colour: 'red', may: ['triage', 'treat', 'record', 'resuscitate', 'discharge', 'transfer', 'admit', 'die'], more: {'clinician_name': 'Oluwadamilola Adeyemi-Okonkwo', 'treatment_started_at': '2027-03-02T05:30:00Z', 'encounter_id': 'v1', 'resuscitations': 2, 'resuscitation': {'id': 'rsfalse', 'started_at': '2027-03-02T06:30:00Z'}}),
  _emergency('em4', 'deceased', colour: 'red', more: {'closed_at': '2027-03-02T06:40:00Z', 'died_at': '2027-03-02T06:35:00Z', 'cause_of_death': 'Heart attack', 'disposition_note': 'The family was told by the doctor in the quiet room', 'admission_id': null}),
  _emergency('em5', 'admitted', colour: 'green', more: {'closed_at': '2027-03-02T06:40:00Z', 'admission_id': 'st1'}),
];

/// An operation at one step of the way.
Map<String, dynamic> _operation(String id, String step, {String status = 'scheduled', List<String> phases = const [], List<String> may = const [], Map<String, dynamic> more = const {}}) => {
      'id': id, 'facility_id': 'f1', 'patient_id': 'p1', 'patient': _who, 'procedure_name': 'Repair of an inguinal hernia with a mesh', 'laterality': 'left', 'status': status, 'step': step, 'theatre_id': 'r1', 'theatre_name': 'Theatre 1, second floor',
      'surgeon_membership_id': 'm2', 'surgeon_name': 'Chukwuemeka Nwachukwu-Eze', 'anaesthetist_membership_id': 'm1', 'anaesthetist_name': 'Oluwadamilola Adeyemi-Okonkwo', 'mine': true, 'phases': phases,
      'scheduled_start': '2027-03-02T06:30:00Z', 'scheduled_end': '2027-03-02T07:45:00Z', 'planned_by_name': 'Hawa Invented', 'notes': 'A mesh of 10 by 15 cm has to be ready, and the patient is afraid of needles',
      'consent_confirmed_by_name': step == 'consent' ? null : 'Chukwuemeka Nwachukwu-Eze', 'consent_confirmed_at': step == 'consent' ? null : '2027-03-01T15:00:00Z',
      'checklists': [for (final p in phases) {'phase': p, 'confirmed_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'confirmed_at': '2027-03-02T06:20:00Z', 'items': {'identity_confirmed': true}}],
      'implants': 0, 'supplies': 0, 'stay': {'id': 'st1', 'ward': 'Female surgical ward, second floor', 'bed': '12'}, 'allowed': {for (final m in may) m: true}, ...more,
    };
final _operations = [
  _operation('op1', 'consent', may: ['consent', 'move', 'cancel']),
  _operation('op2', 'sign_in', may: ['checklist', 'move', 'cancel', 'anaesthesia'], more: {'next_checklist': {'phase': 'sign_in', 'items': ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete']}}),
  _operation('op3', 'sign_out', status: 'in_progress', phases: ['sign_in', 'time_out'], may: ['checklist', 'anaesthesia', 'implants', 'supplies'], more: {
    'actual_start': '2027-03-02T06:35:00Z', 'implants': 2, 'supplies': 1, 'anaesthesia': {'id': 'ar1', 'technique': 'spinal', 'started_at': '2027-03-02T06:10:00Z'}, 'next_checklist': {'phase': 'sign_out', 'items': ['procedure_recorded', 'counts_correct', 'specimens_labelled', 'recovery_concerns_stated']},
  }),
  _operation('op4', 'in_recovery', status: 'completed', phases: ['sign_in', 'time_out', 'sign_out'], may: ['implants', 'recovery'], more: {
    'actual_start': '2027-03-02T05:35:00Z', 'actual_end': '2027-03-02T06:25:00Z', 'anaesthesia': {'id': 'ar2', 'technique': 'general', 'finalized_at': '2027-03-02T06:30:00Z'}, 'recovery': {'id': 'rc1', 'arrived_at': '2027-03-02T06:30:00Z'},
  }),
  _operation('op5', 'cancelled', status: 'cancelled', more: {'cancel_reason': 'The patient has a fever since last night', 'anaesthetist_membership_id': null, 'anaesthetist_name': null, 'mine': false, 'stay': null}),
];
Map<String, dynamic> _anaesthesia({bool closed = false}) => {
      'id': 'ar1', 'technique': 'spinal', 'asa_class': 3, 'emergency': true, 'pre_op_assessment': 'High blood pressure, well treated. Ate last at ten in the evening.', 'airway': 'Opens the mouth widely, no loose teeth', 'recorded_by_name': 'Oluwadamilola Adeyemi-Okonkwo',
      'started_at': '2027-03-02T06:10:00Z', if (closed) 'finalized_at': '2027-03-02T06:30:00Z', if (closed) 'finalized_by_name': 'Oluwadamilola Adeyemi-Okonkwo',
      'events': [
        {'kind': 'drug', 'label': 'Bupivacaine, heavy', 'value': 12.5, 'unit': 'mg', 'note': 'Between the third and fourth lumbar vertebra, at the first attempt', 'recorded_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'occurred_at': '2027-03-02T06:15:00Z'},
        for (final (what, n, unit) in [('Pulse', 72, '/min'), ('Systolic pressure', 124, 'mmHg'), ('Diastolic pressure', 78, 'mmHg'), ('Oxygen', 99, '%')]) {'kind': 'vital', 'label': what, 'value': n, 'unit': unit, 'recorded_by_name': 'Chukwuemeka Nwachukwu-Eze', 'occurred_at': '2027-03-02T06:20:00Z'},
      ],
    };
Map<String, dynamic> _recovery({bool left = false}) => {
      'id': 'rc1', 'arrived_at': '2027-03-02T06:30:00Z', 'arrived_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'min_score': 9, if (left) 'discharged_at': '2027-03-02T07:40:00Z', if (left) 'discharged_by_name': 'Hawa Invented', if (left) 'discharged_to': 'icu', if (left) 'override_reason': 'Needs to be watched there',
      'observations': [for (final (n, s) in [6, 8].indexed) {'aldrete_score': s, 'pain_score': 4 - n, 'note': 'The dressing is dry, and the patient asks for water', 'recorded_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'observed_at': '2027-03-02T06:${40 + n}:00Z'}],
    };
final _implants = [
  for (final out in [false, true])
    {'id': 'ip$out', 'case_id': 'op3', 'device_name': 'Mesh for a hernia, light, 10 by 15 cm', 'manufacturer': 'Invented Medical Supplies', 'model_number': 'M-1015', 'serial_number': 'SN-2027-000123', 'lot_number': 'LOT-88', 'site': 'Left groin', 'implanted_by_name': 'Chukwuemeka Nwachukwu-Eze', 'implanted_at': '2027-03-02T06:50:00Z', if (out) 'removed_at': '2027-03-02T07:10:00Z', if (out) 'removal_note': 'Wrong size, another one was put in', 'patient': _who},
];

final _scans = [
  _scan('im1', 'examine', priority: 'stat', status: 'ordered', may: ['book', 'start', 'cancel']),
  _scan('im2', 'report', priority: 'urgent', may: ['attach', 'report']),
  _scan('im3', 'sign', may: ['change'], report: {'id': 'rp1', 'version_no': 1, ..._finding, 'final': false, 'kind': 'draft', 'radiologist_name': 'Oluwadamilola Adeyemi-Okonkwo'}),
  _scan('im4', null, status: 'reported', may: ['amend'], report: {
    'id': 'rp2', 'version_no': 2, ..._finding, 'final': true, 'kind': 'amendment', 'amendment_reason': 'The size of the largest stone was written wrongly.', 'radiologist_name': 'Chukwuemeka Nwachukwu-Eze', 'signed_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'signed_at': '2027-03-02T07:00:00Z',
    'versions': [for (final n in [1, 2]) {'version_no': n, 'kind': n == 1 ? 'draft' : 'amendment', ..._finding, 'signed': true, 'author_name': 'Oluwadamilola Adeyemi-Okonkwo', 'amendment_reason': n == 1 ? null : 'The size was wrong.', 'created_at': '2027-03-02T06:40:00Z'}],
  }),
];

/// The stock, with an item in every state and two places.
Map<String, dynamic> _stocked(String id, String name, Map<String, dynamic> more) => {
      'id': id, 'code': 'CON-$id', 'name': name, 'type': 'consumable', 'unit': 'box', 'reorder_level': '20.000', 'track_expiry': true, 'is_active': true, 'on_hand': '1680.000', 'expired': '0.000', 'on_order': '0.000', 'low': false, 'next_expiry': '2028-08-31', 'expires_soon': false,
      'places': [{'location_id': 'pl1', 'name': 'Central medical store', 'on_hand': '1500.000', 'expired': '0.000'}, {'location_id': 'pl2', 'name': 'Female medical ward cupboard', 'on_hand': '180.000', 'expired': '0.000'}], ...more,
    };
final _low = _stocked('it2', 'Intravenous cannula, size 20, with injection port', {'on_hand': '12.000', 'expired': '40.000', 'on_order': '200.000', 'low': true, 'next_expiry': '2027-03-31', 'expires_soon': true});
final _buyLines = [for (final (i, n, got) in [('it1', 'Examination gloves, medium', '100.000'), ('it2', 'Intravenous cannula, size 20, with injection port', '0.000')]) {'id': 'bl$i', 'item_id': i, 'name': n, 'code': 'CON-$i', 'unit': 'box', 'track_expiry': true, 'quantity': '1200.000', 'quantity_ordered': '1200.000', 'quantity_received': got, 'unit_cost_minor': 1250000, 'on_hand': '12.000', 'reorder_level': '20.000'}];
Map<String, dynamic> _asked(String status, [Map<String, dynamic> more = const {}]) => {
      'id': 'rq-$status', 'facility_id': 'f1', 'status': status, 'requested_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'mine': false, 'created_at': '2027-03-01T08:00:00Z', 'notes': 'Two wards run out before the end of the week.', 'items': _buyLines,
      'decided_by_name': status == 'submitted' ? null : 'Chukwuemeka Nwachukwu-Eze', 'decided_at': status == 'submitted' ? null : '2027-03-01T10:00:00Z', 'decision_note': status == 'rejected' ? 'We have enough until April.' : null, 'order': null,
      'allowed': {'decide': status == 'submitted', 'order': status == 'approved'}, ...more,
    };
Map<String, dynamic> _bought(String status, [Map<String, dynamic> more = const {}]) => {
      'id': 'po-$status', 'po_number': 'PO-000012', 'facility_id': 'f1', 'status': status, 'supplier_name': 'Invented Medical Supplies and Logistics Limited', 'created_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'mine': status == 'draft', 'created_at': '2027-03-01T08:00:00Z',
      'approved_by_name': 'Chukwuemeka Nwachukwu-Eze', 'approved_at': status == 'draft' ? null : '2027-03-01T10:00:00Z', 'expected_date': '2027-02-28', 'notes': 'Deliver at the back gate before noon.', 'total_minor': 3000000000, 'items': _buyLines,
      'allowed': {'approve': false, 'cancel': true, 'receive': status != 'draft'},
      'receipts': [{'grn_number': 'GRN-000004', 'received_at': '2027-03-02T07:00:00Z', 'received_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'location_name': 'Central medical store', 'notes': 'One box was wet and went back.', 'items': [{..._buyLines.first, 'quantity': '100.000', 'batch_number': 'LOT-2027-1181', 'expiry_date': '2028-08-31'}]}], ...more,
    };

final _visit = {
  'id': 'v1', 'patient_id': 'p1', 'facility_id': 'f1', 'type': 'outpatient', 'status': 'open', 'started_at': '2027-03-02T07:00:00Z', 'ended_at': null, 'disposition': null, 'chief_complaint': 'Cough and fever for three days', 'follow_up_instructions': 'Come back in one week',
  'diagnoses': [{'description': 'Malaria', 'is_primary': true}], 'vital_signs': [{'recorded_at': '2027-03-02T07:10:00Z', 'pulse_bpm': 80, 'temperature_c': 38.2, 'systolic_mmhg': 120, 'diastolic_mmhg': 80}],
  'notes': [{'id': 'n1', 'type': 'soap', 'latest_version_no': 2, 'signed': true}, {'id': 'n2', 'type': 'nursing', 'latest_version_no': 1, 'signed': false}], 'prescriptions': [_order('rx2', 'issued'), _order('rx3', 'rejected')], 'referrals': [],
};

/// Prescriptions as the people who treat the patient see them, with everything filled in.
Map<String, dynamic> _order(String id, String status, [Map<String, dynamic> more = const {}]) => {
      'id': id, 'prescription_number': 'RX-000012', 'status': status, 'created_at': '2027-03-01T09:00:00Z', 'valid_until': '2027-03-31T09:00:00Z', 'prescriber_name': 'Oluwadamilola Adeyemi-Okonkwo', 'expired': false, 'repeats_left': 3, 'repeat_interval_days': 28, 'replaces_number': 'RX-000011',
      'rejected_because': status == 'rejected' ? 'We have 10 mg tablets only. Please change the dose or the medicine.' : null, 'cancel_reason': null, 'allergy_override_reason': 'Had it twice this year without any reaction, no other choice', 'duplicate_override_reason': 'The other one is for the evening',
      'allowed': {'cancel': true, 'revise': true, 'stop': true, 'again': true, 'repeat': true},
      'items': [
        {'id': '${id}a', 'medication_id': 'm1', 'medication_name': 'Amoxicillin with clavulanic acid 625 mg', 'dose': '1 tablet', 'route': 'oral', 'frequency': 'every 8 hours, not on an empty stomach', 'duration_days': 7, 'quantity': 21, 'dispensed': 7, 'unit': 'tablet', 'instructions': 'Finish the course even when you feel better', 'is_current': true, 'is_controlled': false, 'stopped_at': null},
        {'id': '${id}b', 'medication_id': null, 'medication_name': 'Morphine sulphate', 'dose': '5 mg', 'route': 'sc', 'frequency': 'when in pain', 'duration_days': 2, 'quantity': null, 'dispensed': 0, 'unit': null, 'instructions': null, 'is_current': true, 'is_controlled': true, 'stopped_at': null},
        {'id': '${id}c', 'medication_id': 'm3', 'medication_name': 'Ibuprofen 400 mg', 'dose': '1 tablet', 'route': 'oral', 'frequency': '3 times a day', 'duration_days': 3, 'quantity': 9, 'dispensed': 9, 'unit': 'tablet', 'instructions': null, 'is_current': false, 'is_controlled': false, 'stopped_at': '2027-03-01T18:00:00Z', 'stopped_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'stop_reason': 'Kidneys are not working well enough'},
      ], ...more,
    };

const _measures = [{'id': 'hb', 'name': 'Haemoglobin', 'unit': 'g/dL', 'result_type': 'numeric'}, {'id': 'wc', 'name': 'White cells', 'unit': '10^9/L', 'result_type': 'numeric'}, {'id': 'mp', 'name': 'Malaria parasites', 'result_type': 'option', 'options': ['Not seen', 'Seen']}];
Map<String, dynamic> _labTest(String id, String test, String status, [Map<String, dynamic> more = const {}]) => {'id': id, 'test': test, 'status': status, 'kind': 'standard', 'specimen_type': 'blood', 'container': 'EDTA tube', 'results': [], 'parameters': _measures, 'due_at': '2027-03-02T09:00:00Z', 'overdue': status != 'verified', ...more};

/// A laboratory request with a test at every step.
final _bench = {
  'id': 'r2', 'request_number': 'LAB-000002', 'facility_id': 'f1', 'priority': 'stat', 'status': 'in_progress', 'patient': _who, 'clinical_notes': 'Pale and tired for two weeks', 'ordered_by_name': 'Dr Musa Abubakar-Tafawa', 'created_at': '2027-03-02T07:00:00Z', 'needs': [],
  'items': [
    _labTest('t1', 'Full blood count', 'pending', {'sent_back_because': 'Clotted sample', 'results': [{'id': 'x1', 'parameter': 'Haemoglobin', 'value': '13', 'unit': 'g/dL', 'flag': 'normal'}]}),
    _labTest('t2', 'Prothrombin time and international normalised ratio', 'pending', {'parameters': [{'id': 'pt', 'name': 'Prothrombin time', 'unit': 's', 'result_type': 'numeric', 'qc_problem': 'No passing quality-control run for Prothrombin time in the last 24 hours. Run QC before reporting patient results.'}]}),
    _labTest('t3', 'Urinalysis', 'pending', {'specimen_type': 'urine', 'container': 'Sterile container', 'collection_instructions': 'Midstream sample, first of the morning'}),
    _labTest('t4', 'Potassium', 'resulted', {'results': [{'id': 'x4', 'parameter': 'Potassium', 'value': '6.9', 'unit': 'mmol/L', 'flag': 'critical_high', 'reference': '3.5 - 5.1', 'comment': 'Not haemolysed', 'delta_flag': true, 'delta_previous': 4.1, 'delta_change_percent': 68.3}]}),
    _labTest('t5', 'Malaria film', 'verified', {'results': [{'id': 'x5', 'parameter': 'Parasites', 'value': 'Not seen', 'flag': 'unflagged', 'correction_reason': 'Slide was read again'}]}),
    _labTest('t6', 'Widal', 'cancelled', {'cancel_reason': 'Ordered by mistake'}),
    _labTest('t7', 'Blood culture', 'pending', {'kind': 'microbiology', 'parameters': []}),
  ],
  'samples': [
    {'id': 's1', 'accession_number': 'ACC-20270302-0001', 'specimen_type': 'blood', 'status': 'received', 'collected_at': '2027-03-02T07:10:00Z'},
    {'id': 's2', 'accession_number': 'ACC-20270302-0002', 'specimen_type': 'urine', 'status': 'rejected', 'collected_at': '2027-03-02T07:10:00Z', 'rejection_reason': 'Leaking'},
    {'id': 's3', 'accession_number': 'ACC-20270302-0003', 'specimen_type': 'stool', 'status': 'collected', 'collected_at': '2027-03-02T07:10:00Z'},
  ],
};

/// Somebody in a bed, and a ward with a bed in every state.
const _stay = {
  'id': 'st1', 'number': 'ADM-000012', 'status': 'admitted', 'source': 'emergency', 'facility_id': 'f1', 'ward_id': 'w1', 'ward_name': 'Female medical ward, second floor', 'bed_label': 'F12', 'patient': _who, 'attending_name': 'Oluwadamilola Adeyemi-Okonkwo',
  'admitted_at': '2027-02-27T07:00:00Z', 'admitted_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'reason': 'Severe pneumonia with low oxygen, for oxygen and antibiotics into a vein.',
};
final _pastStay = {..._stay, 'id': 'st0', 'status': 'discharged', 'discharged_at': '2027-02-28T15:00:00Z', 'discharged_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'discharge_type': 'lama', 'discharge_summary': 'Asked to leave before the treatment was finished.'};
const _history = [
  {'bed_label': 'F2', 'ward_name': 'Maternity', 'event': 'assigned', 'occurred_at': '2027-02-27T07:00:00Z'},
  {'bed_label': 'F2', 'ward_name': 'Maternity', 'event': 'vacated', 'occurred_at': '2027-02-28T07:00:00Z'},
  {'bed_label': 'F12', 'ward_name': 'Female medical ward, second floor', 'event': 'assigned', 'occurred_at': '2027-02-28T07:00:00Z'},
];
final _beds = [for (final (i, st) in ['available', 'occupied', 'cleaning', 'out_of_service'].indexed) {'id': 'bd$i', 'ward_id': 'w1', 'facility_id': 'f1', 'label': 'F1$i', 'status': st, 'status_note': st == 'out_of_service' ? 'Mattress missing, asked the store for a new one' : null, 'updated_at': '2027-03-02T06:00:00Z', 'admission': st == 'occupied' ? _stay : null}];

// The same ward: what its patients get, a round half done, and handovers with everything filled in.
const _long = 'Breathing is easier than yesterday, still needs oxygen at two litres a minute. Eats half of the meals and drinks well.';
const _given = {'id': 'd1', 'item_id': 'o1', 'name': 'Ceftriaxone sodium', 'status': 'given', 'dose_given': '1 g', 'administered_at': '2027-03-02T06:10:00Z', 'recorded_at': '2027-03-02T06:12:00Z', 'by': 'Oluwadamilola Adeyemi-Okonkwo', 'witness': null, 'reason': null, 'corrects_id': 'd2', 'superseded': false};
final _ordered = [
  {'id': 'o1', 'name': 'Ceftriaxone sodium', 'product': '1 g injection', 'dose': '1 g', 'route': 'iv', 'frequency': 'every 12 hours', 'instructions': 'Slowly, over three to five minutes', 'duration_days': 7, 'prescribed_at': '2027-02-27T08:00:00Z', 'prescribed_by': 'Oluwadamilola Adeyemi-Okonkwo', 'state': 'current', 'prescription_status': 'verified', 'stopped_because': null, 'is_controlled': false, 'entries_count': 3, 'last': _given, 'last_given': _given},
  {'id': 'o2', 'name': 'Morphine sulphate', 'product': '10 mg/mL injection', 'dose': '5 mg', 'route': 'sc', 'frequency': 'when in pain, not more often than every four hours', 'instructions': null, 'duration_days': 2, 'prescribed_at': '2027-02-27T08:00:00Z', 'prescribed_by': 'Oluwadamilola Adeyemi-Okonkwo', 'state': 'current', 'prescription_status': 'issued', 'stopped_because': null, 'is_controlled': true, 'entries_count': 1, 'last': {..._given, 'status': 'refused', 'dose_given': null, 'reason': 'Says that the pain is gone and that the last one made them feel sick'}, 'last_given': null},
  {'id': 'o3', 'name': 'Ibuprofen', 'product': null, 'dose': '400 mg', 'route': 'oral', 'frequency': 'three times daily', 'instructions': 'After food', 'duration_days': 3, 'prescribed_at': '2027-02-27T08:00:00Z', 'prescribed_by': 'Oluwadamilola Adeyemi-Okonkwo', 'state': 'stopped', 'prescription_status': 'verified', 'stopped_at': '2027-02-28T08:00:00Z', 'stopped_by': 'Oluwadamilola Adeyemi-Okonkwo', 'stopped_because': 'Kidneys are not working well enough', 'is_controlled': false, 'entries_count': 0, 'last': null, 'last_given': null},
];
final _bedside = {'admission_id': 'st1', 'bed': 'F12', 'ward_name': 'Female medical ward, second floor', 'patient': _who, 'allergies': [{'allergen': 'Penicillin', 'severity': 'life_threatening'}], 'medicines': _ordered};
final _chart = {
  ..._bedside, 'status': 'admitted', 'facility_id': 'f1',
  'entries': [
    _given,
    {..._given, 'id': 'd2', 'dose_given': '10 g', 'corrects_id': null, 'superseded': true},
    {..._given, 'id': 'd3', 'item_id': 'o2', 'name': 'Morphine sulphate', 'dose_given': '5 mg', 'administered_at': '2027-02-28T22:10:00Z', 'corrects_id': null, 'witness': 'Oluwadamilola Adeyemi-Okonkwo'},
    {..._given, 'id': 'd4', 'status': 'missed', 'dose_given': null, 'administered_at': '2027-02-28T18:10:00Z', 'corrects_id': null, 'reason': 'Not in stock, asked the pharmacy for more'},
  ],
  'before': [{'id': 'o9', 'name': 'Lisinopril', 'dose': '10 mg', 'route': 'oral', 'frequency': 'once daily', 'prescribed_at': '2027-02-10T08:00:00Z'}],
};
const _seen = {'admission_id': 'st1', 'bed': 'F12', 'patient': _who, 'seen_at': '2027-03-01T08:00:00Z', 'seen_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'note': _long, 'plan': 'Go on with ceftriaxone. Try without oxygen this evening. Chest X-ray tomorrow.', 'needs_review': true};
final _round = {
  'id': 'wr1', 'status': 'open', 'ward_name': 'Female medical ward, second floor', 'started_at': '2027-03-02T06:30:00Z', 'started_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'patients_on_ward': null, 'patients_seen': null, 'summary_text': null, 'entries': [_seen],
  'not_seen': [{'admission_id': 'st2', 'bed': 'F2', 'patient': {..._who, 'id': 'p2'}, 'last_entry': _seen}, {'admission_id': 'st3', 'bed': 'Side room 4, isolation', 'patient': {..._who, 'id': 'p3'}, 'last_entry': null}],
};
const _toSay = {'risk': 'high', 'situation': _long, 'background': 'Severe pneumonia, day 4. Allergic to penicillin.', 'assessment': 'Better, but oxygen drops to 88 percent when walking.', 'recommendation': 'Oxygen reading every two hours. Call the doctor below 90 percent.'};
final _handover = {
  'id': 'ho1', 'shift': 'night', 'ward_name': 'Female medical ward, second floor', 'handed_over_at': '2027-03-02T06:00:00Z', 'handed_over_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'acknowledged_at': null, 'is_yours': false, 'patients_on_ward': 3, 'summary': 'One oxygen cylinder is nearly empty. The lift is out of order.',
  'items': [{'admission_id': 'st2', 'bed': 'F2', 'patient': _who, ..._toSay, 'risk': 'watch'}, {'admission_id': 'st1', 'bed': 'F12', 'patient': _who, ..._toSay}],
  'patients_without_item': [{..._who, 'admission_id': 'st3', 'bed': 'F3'}],
};

Map<String, dynamic> _booking(String id, String status) => {
      'id': id, 'reference': 'BK-7F3K9Q2M', 'status': status, 'starts_at': _now.add(const Duration(hours: 3)).toUtc().toIso8601String(), 'name': 'Oluwaseun Adeyemi-Bakare Olanrewaju',
      'service': 'General consultation with a senior physician', 'note': _long, 'phone': '+2348030000000', 'date_of_birth': '1990-05-05', 'sex': 'female', 'price_minor': 1250000, 'paid': true, 'created_at': '2027-03-01T10:00:00Z',
    };

void _answers(FakeServer s) {
  void list(String path, List<Map<String, dynamic>> rows) => s.routes['GET $path'] = (r) => json({'data': rows, 'next_cursor': null});
  void one(String path, Map<String, dynamic> row) => s.routes['GET $path'] = (r) => json({'data': row});
  list('patients', [{..._who, 'status': 'active'}, {..._who, 'id': 'p2', 'name': 'Bola Ade', 'status': 'deceased'}]);
  one('patients/p1', {..._who, 'status': 'active', 'blood_group': 'O+', 'contacts': [{'kind': 'next_of_kin', 'phone': '08031234567'}], 'identifiers': [{'type': 'nin', 'value': '*******4321'}]});
  one('patients/p1/medical-history', {'allergies': [{'allergen': 'penicillin', 'severity': 'life_threatening', 'status': 'active'}]});
  one('patients/p2/medical-history', {'allergies': []});
  one('patients/p1/app-access', {'connected': false});
  final orders = [for (final (id, status) in [('rx2', 'issued'), ('rx3', 'rejected'), ('rx4', 'completed'), ('rx5', 'cancelled'), ('rx6', 'verified')]) _order(id, status)];
  list('patients/p1/prescriptions', orders);
  for (final o in orders) {
    one('prescriptions/${o['id']}', o);
  }
  s.routes['GET imaging-requests'] = (r) => json({'data': _scans, 'next_cursor': 'more', 'counts': {'open': 3, 'examine': 1, 'finish': 0, 'report': 1, 'sign': 1}});
  for (final i in _scans) {
    one('imaging-requests/${i['id']}', i);
  }
  s.routes['GET imaging-files/x1'] = (r) => http.Response.bytes(convert.base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 200);
  list('imaging-services', [for (final (i, n) in ['Chest X-ray, seen from the front and from the side', 'Ultrasound of the abdomen and pelvis'].indexed) {'id': 'sv$i', 'code': 'IMG-$i', 'name': n, 'modality': i == 0 ? 'xray' : 'ultrasound', 'body_part': 'chest', 'preparation_instructions': 'Nothing to eat for six hours before. Water is allowed.', 'price_minor': i == 0 ? 125000000 : null, 'is_active': i == 0}]);
  s.routes['GET patients/p1/death'] = (r) => json({'error': {'code': 'not_found', 'message': 'None.'}}, 404);
  list('appointments', [_appt('a1', 'requested', 9), _appt('a2', 'confirmed', 10), _appt('a3', 'checked_in', 11), _appt('a4', 'no_show', 12)]);
  list('facilities', [{'id': 'f1', 'name': 'Main Hospital, Victoria Island'}, {'id': 'f2', 'name': 'Annex'}]);
  list('slots', [for (var h = 9; h < 15; h++) {'id': 's$h', 'facility_id': 'f1', 'provider_membership_id': 'm1', 'starts_at': DateTime(2027, 3, 2, h).toUtc().toIso8601String(), 'ends_at': DateTime(2027, 3, 2, h, 30).toUtc().toIso8601String(), 'status': 'open'}]);
  list('queues', [{'id': 'q1', 'name': 'Outpatient department', 'facility_id': 'f1', 'status': 'open'}, {'id': 'q2', 'name': 'Antenatal', 'facility_id': 'f1', 'status': 'closed'}]);
  s.routes['GET queues/q1'] = (r) => json({'data': {'id': 'q1', 'name': 'Outpatient department', 'facility_id': 'f1', 'status': 'open'}, 'entries': [_entry(3, 'waiting', 'emergency'), _entry(4, 'waiting', 'urgent'), _entry(1, 'called', 'normal'), _entry(112, 'in_service', 'normal')]});
  list('invoices', [_invoice('issued', paid: 20000000), _invoice('draft'), {..._invoice('issued'), 'payment_status': 'paid', 'balance_minor': 0}, _invoice('void')]);
  one('invoices/inv1', _invoice('issued', paid: 20000000));
  one('invoices/inv2', _invoice('draft'));
  list('pharmacy/prescriptions', [{'id': 'rx1', 'status': 'issued', 'patient': _who, 'item_count': 3, 'items_count': 3, 'created_at': '2027-03-02T07:00:00Z'}]);
  one('pharmacy/prescriptions/rx1', _rx('issued'));
  list('stock-locations', [{'id': 'loc1', 'name': 'Main dispensary, ground floor', 'facility_id': 'f1', 'is_active': true}, {'id': 'loc2', 'name': 'Ward', 'facility_id': 'f1', 'is_active': true}]);
  list('lab-requests', [for (final (i, st, pr) in [('r1', 'completed', 'routine'), ('r2', 'collected', 'stat'), ('r3', 'cancelled', 'urgent')]) {'id': i, 'status': st, 'priority': pr, 'created_at': '2027-03-02T07:00:00Z', 'request_number': 'LAB-00000$i', 'patient': _who, 'tests': ['Full blood count', 'Malaria film'], 'overdue': st == 'collected', 'needs': [if (st == 'collected') ...['collect', 'receive', 'enter', 'verify']]}]);
  one('lab-requests/r2', _bench);
  one('wards/w1', {'id': 'w1', 'facility_id': 'f1', 'name': 'Female medical ward, second floor', 'is_active': true, 'daily_rate_minor': 1500000, 'beds': _beds});
  list('beds', [_beds.first]);
  s.routes['GET admissions'] = (r) => json({'data': r.url.queryParameters['patient_id'] == 'p2' ? [] : r.url.queryParameters['status'] == 'admitted' ? [_stay] : [_stay, _pastStay]});
  list('admissions/attending', [{'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'is_you': true}]);
  one('admissions/st1', {..._stay, 'bed_history': _history});
  one('admissions/st0', {..._pastStay, 'bed_history': _history});
  for (final id in ['st0', 'st1']) {
    one('admissions/$id/bed-days', {'days': 4, 'total_minor': 6000000, 'unbilled_days': 2, 'unbilled_minor': 3000000, 'unpriced_days': 1});
  }
  list('wards/w1/medicines', [_bedside, {..._bedside, 'admission_id': 'st2', 'bed': 'F2', 'allergies': [], 'medicines': []}]);
  for (final id in ['st0', 'st1']) {
    one('admissions/$id/medicines', {..._chart, 'status': id == 'st1' ? 'admitted' : 'discharged'});
    list('admissions/$id/round-entries', [_seen, _seen, _seen]);
  }
  list('medication-administrations/witnesses', [{'membership_id': 'm2', 'name': 'Oluwadamilola Adeyemi-Okonkwo'}]);
  list('wards/w1/rounds', [_round, {..._round, 'id': 'wr0', 'status': 'ended', 'patients_on_ward': 18, 'patients_seen': 17}]);
  one('ward-rounds/wr1', _round);
  one('ward-rounds/wr0', {..._round, 'status': 'ended', 'ended_at': '2027-03-02T07:30:00Z', 'ended_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'summary_text': _long, 'not_seen': null});
  list('wards/w1/handovers', [_handover, {..._handover, 'id': 'ho0', 'shift': 'afternoon', 'acknowledged_at': '2027-03-01T21:00:00Z', 'acknowledged_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'high_risk': 0}]);
  one('ward-handovers/ho1', _handover);
  one('wards/w1/handover-draft', {'ward_id': 'w1', 'ward_name': 'Female medical ward, second floor', 'last_handover_id': 'ho1', 'patients': [{'admission_id': 'st1', 'bed': 'F12', 'patient': _who, 'last_item': {..._toSay, 'handed_over_at': '2027-03-02T06:00:00Z'}}, {'admission_id': 'st2', 'bed': 'F2', 'patient': _who, 'last_item': null}]});
  list('lab-quality-controls', [for (final (i, o) in ['pass', 'fail'].indexed) {'id': 'qc$i', 'parameter': 'Haemoglobin', 'unit': 'g/dL', 'result_type': 'numeric', 'level': 'normal', 'lot_number': 'LOT-2027-11', 'measured_value': '13.5000', 'acceptable_low': '12.0000', 'acceptable_high': '14.0000', 'outcome': o, 'performed_by_name': 'Oluwadamilola Adeyemi-Okonkwo', 'performed_at': '2027-03-02T07:00:00Z'}]);
  one('lab-requests/r1/report', {'request_id': 'r1', 'number': 'LAB-000001', 'patient': _who, 'status': 'completed', 'complete': true, 'tests': [
    {'test': 'Urine culture', 'item_id': 'i3', 'results': [], 'microbiology': {'growth': 'growth', 'gram_stain': 'Gram negative rods', 'comment': 'Repeat after treatment.', 'isolates': [{'organism': 'Escherichia coli', 'colony_count': '>10^5 CFU/mL', 'susceptibilities': [{'antibiotic': 'Nitrofurantoin', 'interpretation': 'S'}, {'antibiotic': 'Ciprofloxacin', 'interpretation': 'I'}, {'antibiotic': 'Ampicillin', 'interpretation': 'R'}]}]}},
    {'test': 'Full blood count', 'item_id': 'i1', 'results': [{'parameter': 'Haemoglobin', 'value': 9.1, 'unit': 'g/dL', 'flag': 'L', 'reference': '12.0 - 15.5'}, {'parameter': 'White cells', 'value': 6.2, 'unit': '10^9/L', 'flag': 'normal', 'reference': '4.0 - 11.0'}]},
    {'test': 'Malaria film', 'item_id': 'i2', 'released_at': '2027-03-02T08:00:00Z', 'results': [{'parameter': 'Parasites', 'value': 'Not seen'}]},
  ]});
  list('encounters', [_visit, {..._visit, 'id': 'v2', 'type': 'emergency', 'status': 'completed', 'disposition': 'discharged'}, {..._visit, 'id': 'v3', 'status': 'cancelled'}]);
  one('encounters/v1', _visit);
  list('patients/p1/vital-signs', [
    {'recorded_at': '2027-03-02T07:10:00Z', 'pulse_bpm': 80, 'temperature_c': 38.2, 'systolic_mmhg': 120, 'diastolic_mmhg': 80, 'respiratory_rate': 18, 'spo2_percent': 97, 'weight_kg': 82.5, 'height_cm': 178, 'bmi': 26.0, 'glucose_mmol_l': 5.4, 'pain_score': 3},
    {'recorded_at': '2027-03-01T07:10:00Z', 'pulse_bpm': 84},
  ]);
  dashboardAnswers(s);
  s.routes['GET inventory/overview'] = (r) => json({'data': [
        _stocked('it1', 'Examination gloves, medium', {}), _low, _stocked('it3', 'Surgical blade', {'on_hand': '0.000', 'low': true, 'places': []}), _stocked('it4', 'Old thermometer', {'is_active': false, 'on_hand': '2.000'}),
      ], 'meta': {'items': 4, 'low': 2, 'unused': 1, 'more': true}});
  one('inventory-items/it2', {..._low, 'stock': [
    for (final (b, p, name, q, e) in [('ba1', 'pl1', 'Central medical store', '40.000', '2027-02-10'), ('ba2', 'pl1', 'Central medical store', '9.000', '2027-03-31'), ('ba3', 'pl2', 'Female medical ward cupboard', '3.000', '2028-08-31')])
      {'location_id': p, 'location': name, 'facility_id': 'f1', 'location_active': true, 'batch_id': b, 'batch_number': 'LOT-2027-$b', 'expiry_date': e, 'expired': b == 'ba1', 'quantity': q},
  ], 'movements': [
    for (final (i, reason) in ['receipt', 'transfer_out', 'transfer_in', 'adjustment', 'dispense', 'sale', 'sale_return', 'expiry_writeoff', 'opening'].indexed)
      {'id': i, 'quantity_delta': i.isEven ? '1200.000' : '-3.000', 'reason': reason, 'batch_number': 'LOT-2027-1181', 'location': 'Female medical ward cupboard', 'actor_name': 'Oluwadamilola Adeyemi-Okonkwo', 'note': 'Two boxes were wet after the roof leaked', 'created_at': '2027-03-01 09:30:00'},
  ]});
  list('stock-locations', [for (final (i, n) in [('pl1', 'Central medical store'), ('pl2', 'Female medical ward cupboard')]) {'id': i, 'name': n, 'type': 'store', 'facility_id': 'f1', 'is_active': true}]);
  list('suppliers', [for (final (i, on) in [('su1', true), ('su2', false)]) {'id': i, 'name': 'Invented Medical Supplies and Logistics Limited $i', 'contact_name': 'Oluwadamilola Adeyemi-Okonkwo', 'phone': '0800 000 0000', 'email': 'orders@supplies.example', 'address': '12 Invented Close, off Long Street, Ikeja', 'is_active': on}]);
  list('purchase-requests', [for (final st in ['submitted', 'approved', 'rejected', 'ordered', 'cancelled']) _asked(st)]);
  list('purchase-orders', [for (final st in ['draft', 'approved', 'partially_received', 'received', 'cancelled']) _bought(st)]);
  one('purchase-requests/rq-submitted', _asked('submitted'));
  one('purchase-requests/rq-approved', _asked('approved', {'order': {'id': 'po-draft', 'po_number': 'PO-000012'}}));
  one('purchase-orders/po-draft', _bought('draft'));
  one('purchase-orders/po-partially_received', _bought('partially_received'));
  one('clinical-notes/n1', {'id': 'n1', 'encounter_id': 'v1', 'patient_id': 'p1', 'type': 'soap', 'latest_version_no': 2, 'signed': true, 'content': 'S: cough and fever for three days.\nO: temperature 38.2.\nA: malaria.\nP: treat and review.', 'versions': [for (final v in [1, 2]) {'version_no': v, 'kind': 'draft', 'content': 'S: cough', 'created_at': '2027-03-02T07:30:00Z', 'signed_at': v == 2 ? '2027-03-02T07:40:00Z' : null}], 'amendments': [{'reason': 'Wrong temperature'}]});
  s.routes['GET clinical-notes/n2'] = (r) => json({'data': {'id': 'n2', 'encounter_id': 'v1', 'patient_id': 'p1', 'type': 'nursing', 'latest_version_no': 1, 'signed': false, 'content': 'Patient comfortable.', 'versions': [], 'amendments': []}});
  list('referrals', [{'id': 'rf1', 'to_name': 'Teaching Hospital', 'specialty': 'Cardiology', 'status': 'sent', 'urgency': 'urgent', 'created_at': '2027-03-02T07:00:00Z'}]);
  one('referrals/rf1/letter', {'number': 'REF-0001', 'patient': _who, 'reason': 'Chest pain on exertion, for assessment', 'items': [{'description': 'ECG', 'amount_minor': 500000}]});
  list('pharmacy/sales', [{'id': 's1', 'sale_number': 'OTC-0001', 'total_minor': 125000, 'status': 'completed', 'payment_method': 'cash', 'returned_minor': 25000, 'created_at': '2027-03-02T07:00:00Z'}]);
  list('claims', [{'id': 'c1', 'number': 'CLM-0001', 'claimed_minor': 2500000, 'status': 'rejected', 'created_at': '2027-03-02T07:00:00Z'}]);
  list('pre-authorizations', [{'id': 'pa1', 'number': 'PA-0001', 'status': 'approved', 'created_at': '2027-03-02T07:00:00Z'}]);
  list('sync/devices', [for (final (i, st) in [('d1', 'requested'), ('d2', 'approved')]) {'id': i, 'name': 'Ward phone', 'platform': 'android', 'status': st, 'requested_at': '2027-03-02T07:00:00Z', 'approved_at': '2027-03-02T07:00:00Z'}]);
}

/// What the dashboard asks for besides the lists.
void dashboardAnswers(FakeServer s) {
  void data(String path, Object value) => s.routes['GET $path'] = (r) => json({'data': value});
  data('appointments/online', [for (final (id, status) in [('b1', 'new'), ('b2', 'confirmed'), ('b3', 'unpaid')]) _booking(id, status)]);
  s.routes['GET marketplace/booking-requests/b2/patient-matches'] = (r) => json({'data': [{'patient_id': 'p1', 'mrn': 'MRN-0000001', 'name': 'Oluwaseun Adeyemi-Bakare Olanrewaju', 'date_of_birth': '1990-05-05', 'reasons': ['same_phone', 'same_name_and_date_of_birth']}]});
  data('patients/p1/appointments', [_appt('a1', 'confirmed', 9)]);
  data('critical-results', [
    {'id': 'c1', 'patient_id': 'p1', 'summary': 'Critical Potassium: 6.9 mmol/L (critical_high)', 'pending_verification': false, 'created_at': '2027-03-02T07:00:00Z', 'patient': _who},
    {'id': 'c2', 'patient_id': 'p1', 'summary': 'A critical value is waiting', 'pending_verification': true, 'created_at': '2027-03-02T07:00:00Z', 'patient': _who},
  ]);
  s.routes['GET notifications/unread-count'] = (r) => json({'data': {'unread': 3}});
  data('notifications', [{'id': 'm1', 'kind': 'critical_result', 'title': 'A critical result is waiting', 'body': 'Open it now.', 'read_at': null, 'created_at': '2027-03-02T07:00:00Z'}]);
  data('wards', [{'id': 'w1', 'facility_id': 'f1', 'name': 'Female medical ward, second floor', 'daily_rate_minor': 1500000}, {'id': 'w2', 'facility_id': 'f2', 'name': 'Maternity'}]);
  data('admissions/occupancy', {'w1': {'occupied': 18, 'available': 2, 'cleaning': 1}, 'w2': {'available': 6}});
  data('emergency/board', _emergencies);
  for (final e in _emergencies) {
    data('emergency/visits/${e['id']}', e);
    data('emergency/visits/${e['id']}/resuscitations', [for (final over in [false, true]) {'id': 'rs$over', 'started_at': '2027-03-02T06:30:00Z', 'started_by_name': 'Oluwadamilola Adeyemi-Okonkwo', if (over) 'ended_at': '2027-03-02T06:52:00Z', if (over) 'outcome': 'rosc', 'events': [for (final (k, d) in [('rhythm', 'Ventricular fibrillation'), ('drug', 'Adrenaline, as written down by the doctor who led the team'), ('shock', '200 J')]) {'kind': k, 'detail': d, 'occurred_at': '2027-03-02T06:35:00Z', 'recorded_by_name': 'Oluwadamilola Adeyemi-Okonkwo'}]}]);
  }
  data('theatre/board', {
    'date': '2027-03-02', 'today': '2027-03-02', 'operations': _operations, 'earlier': [{..._operation('op6', 'consent'), 'scheduled_start': '2027-03-01T09:00:00Z', 'scheduled_end': '2027-03-01T10:00:00Z'}], 'days': [for (var d = 1; d <= 7; d++) {'date': '2027-03-0$d', 'operations': d}],
  });
  data('surgical-cases', _operations);
  for (final o in _operations) {
    data('surgical-cases/${o['id']}', o);
    data('surgical-cases/${o['id']}/anaesthesia', _anaesthesia(closed: o['id'] == 'op4'));
    data('surgical-cases/${o['id']}/recovery', _recovery(left: o['id'] == 'op3'));
    data('surgical-cases/${o['id']}/implants', _implants);
    data('surgical-cases/${o['id']}/supplies', [{'item': 'Drape for operations, sterile, 150 by 200 cm', 'quantity': '2.000', 'unit': 'piece', 'batch_number': 'LOT-2027-1181', 'issued_by_name': 'Hawa Invented', 'issued_at': '2027-03-02T06:40:00Z'}]);
  }
  s.routes['GET surgical-cases/op2/anaesthesia'] = (r) => json({'error': {'message': 'Not found.'}}, 404);
  data('theatres', [for (final (i, open) in [true, true, false].indexed) {'id': 'r${i + 1}', 'facility_id': 'f1', 'name': 'Theatre ${i + 1}, second floor, beside the lift', 'is_active': open}]);
  data('theatre/staff', [{'membership_id': 'm2', 'name': 'Chukwuemeka Nwachukwu-Eze', 'doctor': true, 'is_you': false}, {'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'doctor': false, 'is_you': true}]);
  data('implants', _implants);
  data('hr/today', {'planned': _shifts.take(2).toList(), 'also_here': [{'membership_id': 'm3', 'name': 'Chidinma Okonkwo-Adeyemi', 'in_at': '2027-03-02T06:20:00Z'}], 'on_leave': [{'membership_id': 'm4', 'name': 'Efe Invented', 'until': '2027-03-05'}]});
  data('hr/shifts', _shifts);
  data('hr/staff', _people);
  for (final (i, person) in _people.indexed) {
    data('hr/staff/m${i + 1}', person);
    data('hr/staff/m${i + 1}/leave-balance', _allowances);
    data('hr/staff/m${i + 1}/training', _certificates);
  }
  data('hr/leave-requests', _leaves);
  data('hr/appraisals', _appraisals);
  data('hr/training-courses', [for (final (i, name) in ['Basic life support for ward staff', 'Fire safety'].indexed) {'id': 'c${i + 1}', 'name': name, 'validity_months': 24, 'mandatory': i == 0, 'is_active': true}]);
  data('hr/training/compliance', {'mandatory_courses': 1, 'staff_checked': 2, 'gaps': [for (final (i, status) in ['missing', 'expired', 'expiring'].indexed) {'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'course_id': 'c1', 'course': 'Basic life support for ward staff', 'status': status, 'expires_on': i == 0 ? null : '2027-0${i + 1}-20'}]});
  data('hr/public-holidays', [{'id': 'h1', 'holiday_date': '2027-05-01', 'name': 'Workers\' Day'}]);
  data('my/attendance', {'here_since': '2027-03-02T06:52:00Z', 'facility_id': 'f1', 'events': [{'event': 'in', 'occurred_at': '2027-03-02T06:52:00Z', 'facility_name': 'Main hospital, Victoria Island'}]});
  data('my/shifts', _shifts);
  data('my/leave', _leaves);
  data('my/leave/balance', _allowances);
  data('my/training', _certificates);
  data('my/appraisals', _appraisals.skip(1).toList());
  data('emergency/clinicians', [{'membership_id': 'm1', 'name': 'Oluwadamilola Adeyemi-Okonkwo', 'is_you': true}, {'membership_id': 'm2', 'name': 'Bola Ade', 'is_you': false}]);
  data('inventory/reorder-alerts', [{'name': 'Paracetamol 500mg tablets', 'on_hand': '10.000', 'reorder_level': '50.000', 'unit': 'tablet'}]);
  data('inventory/expiring', [for (final (e, d) in [(true, '2027-02-10'), (false, '2027-03-31')]) {'expired': e, 'expiry_date': d, 'item_id': 'it2', 'name': 'Intravenous cannula, size 20, with injection port', 'unit': 'box', 'batch_number': 'LOT-2027-1181', 'quantity': '40.000', 'location': 'Central medical store', 'location_id': 'pl1', 'batch_id': 'b$e', 'facility_id': 'f1'}]);
  data('finance/collections', [{'method': 'cash', 'payments': 4, 'total_minor': 125000000}, {'method': 'bank_transfer', 'payments': 2, 'total_minor': 60000000}]);
  data('reports/operations', operationsReport);
  data('reports/clinical', clinicalReport);
  data('reports/finance', financeReport);
  data('finance/receivables-aging', {'invoices': 34, 'total_minor': 1284500000, 'buckets_minor': {'0-30': 640000000, '31-60': 400000000, '61-90': 144500000, '90+': 100000000}});
  s.routes['GET finance/trial-balance'] = (r) => json({
        'data': [
          {'code': '1000', 'name': 'Cash on hand', 'type': 'asset', 'debit_minor': 125000000, 'credit_minor': 5000000},
          {'code': '1210', 'name': 'Insurer and HMO receivables', 'type': 'asset', 'debit_minor': 1204500000, 'credit_minor': 0},
          {'code': '4500', 'name': 'Bed and accommodation revenue', 'type': 'revenue', 'debit_minor': 0, 'credit_minor': 1324500000},
        ],
        'totals': {'debit_minor': 1329500000, 'credit_minor': 1329500000},
      });
  data('finance/reconcile', {
    'patient_receivables': {'ledger_minor': 1284500000, 'invoices_minor': 1284000000, 'matches': false},
    'insurer_receivables': {'ledger_minor': 0, 'claims_minor': 0, 'matches': true},
    'unbalanced_entries': ['e1'],
    'unresolved_gateway_payments': {'count': 2, 'amount_minor': 1500000},
    'ok': false,
  });
}

/// Thirty days up to 2 March 2027, as the server counts them.
List<Map<String, dynamic>> _days(Map<String, int> numbers) => [
      for (var i = 29; i >= 0; i--)
        {
          for (final k in ['from', 'to']) k: DateTime(2027, 3, 2 - i).toIso8601String().substring(0, 10),
          for (final n in numbers.entries) n.key: DateTime(2027, 3, 2 - i).weekday > 5 ? 0 : n.value * (1 + i % 4),
        },
    ];
const _period = {'from': '2027-02-01', 'to': '2027-03-02'};
const _before = {'from': '2027-01-02', 'to': '2027-01-31'};
final operationsReport = {
  'period': _period,
  'appointments_by_status': [{'status': 'completed', 'count': 120}, {'status': 'no_show', 'count': 14}],
  'encounters_by_type': [{'type': 'outpatient', 'count': 98}, {'type': 'emergency', 'count': 22}],
  'beds': {'total': 24, 'by_status': [{'status': 'occupied', 'count': 9}, {'status': 'available', 'count': 14}, {'status': 'out_of_service', 'count': 1}], 'occupancy_percent': 39.1},
  'admissions': {'admitted': 12, 'discharged': 9, 'discharges_by_type': [{'type': 'discharged', 'count': 7}, {'type': 'lama', 'count': 2}], 'average_length_of_stay_hours': 76.4},
  'emergency': {'visits': 22, 'by_triage': [{'triage': 'orange', 'count': 9}, {'triage': 'green', 'count': 11}, {'triage': 'unknown', 'count': 2}], 'by_outcome': [{'status': 'discharged', 'count': 17}, {'status': 'waiting', 'count': 3}, {'status': 'in_treatment', 'count': 2}], 'average_wait_to_treatment_minutes': 77.6},
  'theatre': {'cases': 6, 'by_status': [{'status': 'completed', 'count': 4}, {'status': 'scheduled', 'count': 2}], 'average_operation_minutes': 92.5},
  'previous': {..._before, 'appointments': 101, 'visits': 131, 'admitted': 12, 'emergency': 0, 'operations': 0},
  'over_time': _days({'appointments': 2, 'visits': 3, 'admitted': 0, 'emergency': 1, 'operations': 0}),
};
final clinicalReport = {
  'period': _period,
  'top_diagnoses': [{'code': 'B54', 'description': 'Malaria, unspecified', 'count': 31}, {'code': 'I10', 'description': 'Essential (primary) hypertension', 'count': 18}],
  'referrals': [{'status': 'issued', 'urgency': 'urgent', 'count': 1}, {'status': 'issued', 'urgency': 'routine', 'count': 2}, {'status': 'completed', 'urgency': 'routine', 'count': 1}],
  'prescriptions_by_status': [{'status': 'completed', 'count': 44}, {'status': 'issued', 'count': 6}],
  'laboratory': {'tests_ordered': 61, 'tests_verified': 52, 'verified_after_due_time': 5, 'top_tests': [{'test': 'Full blood count with differential', 'count': 22}, {'test': 'Malaria parasite', 'count': 19}]},
  'previous': {..._before, 'prescriptions': 40, 'referrals': 4, 'tests_ordered': 70},
  'over_time': _days({'prescriptions': 1, 'referrals': 0, 'tests_ordered': 2}),
};
final financeReport = {
  'period': _period, 'currency': 'NGN',
  'invoices': {'issued': 48, 'invoiced_minor': 1324500000},
  'revenue_by_category_minor': [{'category': 'bed', 'total_minor': 824500000}, {'category': 'lab', 'total_minor': 500000000}],
  'collected_by_method_minor': [{'method': 'cash', 'total_minor': 125000000}, {'method': 'bank_transfer', 'total_minor': 60000000}],
  'collected_minor': 185000000, 'refunded_minor': 5000000, 'net_collected_minor': 180000000,
  'claims_by_status': [{'status': 'submitted', 'count': 3, 'claimed_minor': 45000000, 'approved_minor': 0, 'settled_minor': 0}, {'status': 'settled', 'count': 2, 'claimed_minor': 30000000, 'approved_minor': 28000000, 'settled_minor': 28000000}],
  'pharmacy_counter_sales': {'count': 17, 'taken_minor': 3450000, 'voided_refunded_minor': 120000},
  'previous': {..._before, 'invoiced_minor': 1200000000, 'collected_minor': 185000000, 'refunded_minor': 0},
  'over_time': _days({'invoiced_minor': 12000000, 'collected_minor': 4000000, 'refunded_minor': 0}),
};

/// A signed-in person with every permission, and a phone unlocked for offline work with something waiting on it.
class Screens {
  Screens._(this._offline);

  final OfflineRig _offline;

  static Future<Screens> open() async {
    final o = await signedInOfflineRig(permissions: permissions, now: DateTime.now().toUtc());
    _answers(o.rig.server);
    installSyncRoutes(o.deviceServer, snapshotItems: [
      {'type': 'patient', 'data': {...patientJson('p1', 'Oluwadamilola', 'Adeyemi-Okonkwo'), 'allergies': [{'allergen': 'penicillin', 'severity': 'severe'}]}},
      {'type': 'patient', 'data': patientJson('p2', 'Bola', 'Ade')},
      {'type': 'encounter', 'data': encounterJson('e1', 'p1')},
      {'type': 'queue', 'data': queueJson('q1', 'OPD')},
      {'type': 'appointment', 'data': appointmentJson('a1', 'p2')},
    ]);
    final m = o.manager;
    await m.init();
    await m.requestDevice(name: 'Ward phone', facilityId: 'f1');
    o.deviceStatus = 'approved';
    await m.checkApproval();
    await m.setPin('135790');
    await m.syncNow();
    await m.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 88}, notes: '');
    await m.registerPatient(firstName: 'Chidi', middleName: '', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male', phone: '');
    return Screens._(o);
  }

  OfflineManager get manager => _offline.manager;

  Widget app(Widget home, {double text = 1, bool desk = false}) => ChangeNotifierProviderHost(
        session: _offline.rig.session,
        child: OfflineScope(
          manager: manager,
          child: MaterialApp(debugShowCheckedModeBanner: false, theme: saloraTheme(), builder: (context, child) => MediaQuery(data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(text)), child: child!), home: Desk(on: desk, child: home)),
        ),
      );

  static final _w1 = Ward(id: 'w1', facilityId: 'f1', name: 'Female medical ward, second floor', type: 'general', isActive: true);

  /// One part of the ward page, in a page like the one it is on.
  Widget _page(Widget Function(NursingRepository nursing, Ward ward) part) => Scaffold(body: ScreenList(wide: true, children: [part(NursingRepository(_offline.rig.session.api), _w1)]));

  Map<String, Widget Function()> get all => {
        'login': () => const LoginScreen(),
        'mfa': () => const MfaScreen(),
        'organization': () => const OrganizationScreen(),
        'forgot': () => const ForgotPasswordScreen(),
        'reset': () => const ResetPasswordScreen(justSent: true),
        'home': () => const HomeScreen(),
        'dashboard': () => Dashboard(again: ValueNotifier(0), now: () => _now),
        'critical results': () => const CriticalResultsScreen(),
        'patients': () => const PatientSearchScreen(),
        'register': () => const RegisterPatientScreen(),
        'patient': () => PatientDetailScreen(patient: patient),
        'patient app': () => PatientAppScreen(patient: patient),
        'vitals': () => VitalsScreen(patient: patient, facilityId: 'f1'),
        'appointments': () => AppointmentListScreen(now: () => _now),
        'online bookings': () => const OnlineBookingsScreen(),
        'online booking to confirm': () => OnlineBookingScreen(booking: OnlineBooking.fromJson(_booking('b1', 'new')), now: () => _now),
        'online booking to match': () => OnlineBookingScreen(booking: OnlineBooking.fromJson(_booking('b2', 'confirmed')), now: () => _now),
        'book': () => BookAppointmentScreen(now: () => _now, patient: patient),
        'queues': () => const QueueListScreen(),
        'queue': () => QueueBoardScreen(queue: QueueInfo(id: 'q1', name: 'Outpatient department', facilityId: 'f1', status: 'open'), autoRefresh: null),
        'invoices': () => const InvoiceListScreen(),
        'invoice': () => const InvoiceScreen(invoiceId: 'inv1'),
        'draft invoice': () => const InvoiceScreen(invoiceId: 'inv2'),
        'pharmacy': () => const PharmacyQueueScreen(),
        'prescription': () => const PrescriptionScreen(prescriptionId: 'rx1'),
        'dispense': () => DispenseScreen(detail: PrescriptionDetail.fromJson(_rx('verified'))),
        'lab requests': () => LabRequestListScreen(patient: patient),
        'lab report': () => const LabReportScreen(requestId: 'r1', status: 'completed'),
        'laboratory': () => LabWorklistScreen(lookEvery: null, now: () => _now),
        'lab request': () => const LabRequestScreen(requestId: 'r2'),
        'lab culture': () => LabCultureScreen(
              request: LabRequestDetail.fromJson(_bench),
              repository: LabRepository(_offline.rig.session.api),
              item: LabItem.fromJson(_labTest('t8', 'Urine culture', 'resulted', {'kind': 'microbiology', 'microbiology': {'growth': 'growth', 'isolates': [{'organism': 'Escherichia coli', 'colony_count': '>10^5 CFU/mL', 'susceptibilities': [{'antibiotic': 'Nitrofurantoin', 'interpretation': 'S'}]}]}})),
            ),
        'lab quality': () => const LabQcScreen(),
        'wards': () => WardBoardScreen(lookEvery: null, now: () => _now),
        'stay': () => StayScreen(stayId: 'st1', now: () => _now),
        'ended stay': () => StayScreen(stayId: 'st0', now: () => _now),
        'stays': () => PatientStaysScreen(patient: patient),
        'admit': () => AdmitScreen(patient: PatientSummary(id: 'p2', mrn: 'MRN-0000002', name: 'Oluwadamilola Adeyemi-Okonkwo', dateOfBirth: '1990-05-17', sex: 'female', status: 'active'), wardId: 'w1', bedId: 'bd0'),
        'admit twice': () => AdmitScreen(patient: patient),
        'move': () => MoveScreen(stay: Stay.fromJson(_stay), repository: WardRepository(_offline.rig.session.api), now: () => _now),
        'discharge': () => DischargeScreen(stay: Stay.fromJson(_stay), repository: WardRepository(_offline.rig.session.api), now: () => _now),
        'ward medicines': () => _page((nursing, ward) => MedicinesPart(ward: ward, repository: nursing, now: () => _now)),
        'medicine chart': () => MedicineChartScreen(stayId: 'st1', walk: [for (final id in ['st1', 'st2']) OnWard(stayId: id, bed: 'F12', name: 'Oluwadamilola Adeyemi-Okonkwo')], now: () => _now),
        'medicines of an ended stay': () => MedicineChartScreen(stayId: 'st0', now: () => _now),
        'record a medicine': () => RecordMedicineScreen(who: OnWard.fromJson(_bedside), facilityId: 'f1', medicine: OrderedMedicine.fromJson(_ordered[1]), wrong: Dose.fromJson({..._given, 'id': 'd3'}), repository: NursingRepository(_offline.rig.session.api), now: () => _now),
        'ward rounds': () => _page((nursing, ward) => RoundsPart(ward: ward, repository: nursing, now: () => _now)),
        'ward round': () => RoundScreen(roundId: 'wr1', now: () => _now),
        'ended round': () => RoundScreen(roundId: 'wr0', now: () => _now),
        'round entry': () => RoundEntryScreen(roundId: 'wr1', patient: (who: OnWard.fromJson(_seen), last: RoundEntry.fromJson(_seen)), repository: NursingRepository(_offline.rig.session.api), now: () => _now),
        'ward handovers': () => _page((nursing, ward) => HandoversPart(ward: ward, repository: nursing, now: () => _now)),
        'handover': () => HandoverScreen(handoverId: 'ho1', now: () => _now),
        'write a handover': () => WriteHandoverScreen(ward: _w1, repository: NursingRepository(_offline.rig.session.api), now: () => _now),
        'stock': () => InventoryScreen(now: () => _now),
        'stock that needs attention': () => InventoryScreen(part: 'attention', now: () => _now),
        'ordering': () => InventoryScreen(part: 'buying', now: () => _now),
        'suppliers': () => InventoryScreen(part: 'suppliers', now: () => _now),
        'stock item': () => ItemScreen(itemId: 'it2', facilityId: 'f1', now: () => _now),
        'ask for supplies': () => AskScreen(facilityId: 'f1', items: [StockedItem.fromJson(_low)]),
        'choose an item': () => PickItemScreen(repository: InventoryRepository(_offline.rig.session.api), facilityId: 'f1'),
        'request for supplies': () => const RequestScreen(requestId: 'rq-submitted'),
        'approved request': () => const RequestScreen(requestId: 'rq-approved'),
        'new order': () => OrderForm(facilityId: 'f1', request: BuyRequest.fromJson(_asked('approved')), now: () => _now),
        'order to a supplier': () => PurchaseScreen(orderId: 'po-partially_received', now: () => _now),
        'order to approve': () => PurchaseScreen(orderId: 'po-draft', now: () => _now),
        'receive goods': () => ReceiveScreen(order: BuyOrder.fromJson(_bought('approved')), now: () => _now),
        'visits': () => EncounterListScreen(patient: patient),
        'visit': () => EncounterScreen(patient: patient, encounterId: 'v1'),
        'signed note': () => const NoteScreen(noteId: 'n1'),
        'draft note': () => const NoteScreen(noteId: 'n2'),
        'referrals': () => const ReferralListScreen(),
        'letter': () => DocumentScreen(title: 'Referral letter', load: (r) => r.referralLetter('rf1')),
        'patient prescriptions': () => PatientPrescriptionsScreen(patient: patient),
        'prescribe on a visit': () => PrescribeScreen(patient: patient, place: const ForVisit('v1'), repository: PrescribingRepository(_offline.rig.session.api), now: () => _now),
        'prescribe in hospital': () => PrescribeScreen(patient: patient, place: const ForStay('st1'), repository: PrescribingRepository(_offline.rig.session.api), now: () => _now),
        'change a prescription': () => PrescribeScreen(patient: patient, change: Order.fromJson(_order('rx2', 'issued')), repository: PrescribingRepository(_offline.rig.session.api), now: () => _now),
        'prescribe again': () => PrescribeScreen(patient: patient, place: const ForVisit('v1'), again: Order.fromJson(_order('rx3', 'rejected')), repository: PrescribingRepository(_offline.rig.session.api), now: () => _now),
        'prescription for clinicians': () => OrderScreen(orderId: 'rx2', patient: patient, now: () => _now),
        'refused prescription': () => OrderScreen(orderId: 'rx3', patient: patient, now: () => _now),
        for (final part in ['today', 'roster', 'leave', 'people', 'training']) 'staff: $part': () => StaffScreen(part: part, now: () => _now),
        for (final id in ['m1', 'm2']) 'one of the staff: $id': () => PersonScreen(personId: id, now: () => _now),
        for (final a in _appraisals) 'appraisal ${a['status']}': () => AppraisalScreen(appraisal: Appraisal(a), name: 'Oluwadamilola Adeyemi-Okonkwo', now: () => _now),
        'read my appraisal': () => AppraisalScreen(appraisal: Appraisal(_appraisals[1]), name: 'Oluwadamilola Adeyemi-Okonkwo', mine: true, now: () => _now),
        'my work': () => MyWorkScreen(now: () => _now),
        for (final part in ['activity', 'care', 'money', 'books']) 'reports: $part': () => ReportsScreen(part: part, now: () => _now, save: (_, __, ___) {}),
        'emergency': () => EmergencyScreen(lookEvery: null, now: () => _now),
        for (final e in _emergencies) 'emergency visit ${e['id']}': () => EmergencyVisitScreen(visitId: '${e['id']}', now: () => _now),
        'emergency visits of a patient': () => PatientEmergencyScreen(patient: patient, now: () => _now),
        'somebody arrived': () => const ArriveScreen(),
        'triage': () => TriageScreen(visit: EmergencyVisit(_emergencies[1]), repository: EmergencyRepository(_offline.rig.session.api), now: () => _now),
        for (final o in ['admitted', 'deceased']) 'leave the emergency department: $o': () => LeaveScreen(visit: EmergencyVisit(_emergencies[2]), repository: EmergencyRepository(_offline.rig.session.api), outcome: o, now: () => _now),
        'resuscitation': () => ResuscitationScreen(visit: EmergencyVisit(_emergencies[2]), repository: EmergencyRepository(_offline.rig.session.api), now: () => _now),
        'theatre': () => TheatreScreen(lookEvery: null, now: () => _now),
        for (final o in _operations) 'operation ${o['id']}': () => OperationScreen(operationId: '${o['id']}', now: () => _now),
        'operations of a patient': () => PatientOperationsScreen(patient: patient, now: () => _now),
        'plan an operation': () => PlanOperationScreen(patient: patient, now: () => _now),
        'move an operation': () => PlanOperationScreen(moving: Operation(_operations[1]), now: () => _now),
        'safety check': () => ChecklistScreen(operation: Operation(_operations[1]), repository: TheatreRepository(_offline.rig.session.api), now: () => _now),
        for (final n in [1, 2, 3]) 'anaesthesia record ${_operations[n]['id']}': () => AnaesthesiaScreen(operation: Operation(_operations[n]), repository: TheatreRepository(_offline.rig.session.api), now: () => _now),
        for (final n in [2, 3]) 'recovery ${_operations[n]['id']}': () => RecoveryScreen(operation: Operation(_operations[n]), repository: TheatreRepository(_offline.rig.session.api), now: () => _now),
        'theatre rooms': () => const RoomsScreen(),
        'find an implant': () => ImplantSearchScreen(now: () => _now),
        'radiology': () => ImagingScreen(lookEvery: null, now: () => _now),
        for (final i in _scans) 'imaging request ${i['id']}': () => ImagingRequestScreen(requestId: '${i['id']}', now: () => _now),
        'write an imaging report': () => ImagingReportScreen(request: Imaging(_scans[1]), repository: ImagingRepository(_offline.rig.session.api), now: () => _now),
        'correct an imaging report': () => ImagingReportScreen(request: Imaging(_scans[3]), repository: ImagingRepository(_offline.rig.session.api), now: () => _now),
        'picture': () => PictureScreen(Imaging(_scans[1]).files.first, request: Imaging(_scans[1])),
        'patient imaging': () => PatientImagingScreen(patient: patient, now: () => _now),
        'ask for imaging': () => AskImagingScreen(patient: patient, place: const ImagingForVisit('v1'), now: () => _now),
        'examinations and prices': () => const ImagingOffersScreen(),
        'sales': () => const SalesListScreen(),
        'insurance': () => const InsuranceScreen(),
        'death': () => DeathRecordScreen(patient: patient, facilityId: 'f1'),
        'phones': () => const DeviceScreen(),
        'offline': () => OfflineScreen(manager: manager),
        'offline vitals': () => OfflineVitalsScreen(manager: manager, patientId: 'p1'),
        'offline register': () => OfflineRegisterScreen(manager: manager),
        'outbox': () => OutboxScreen(manager: manager),
      };
}

/// Every screen with data in it. Tall enough that everything on it is laid out; anything too wide fails the test.
/// [desk] draws them the way the hospital's computers do: tables and two columns.
Future<void> everyScreen(WidgetTester t, Size size, double text, Future<void> Function(String name) check, {bool desk = false}) async {
  t.view.physicalSize = size;
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final screens = (await t.runAsync(Screens.open))!;
  for (final MapEntry(key: name, value: screen) in screens.all.entries) {
    await t.pumpWidget(screens.app(KeyedSubtree(key: UniqueKey(), child: screen()), text: text, desk: desk));
    await t.pumpAndSettle();
    expect(t.takeException(), isNull, reason: '"$name" at ${size.width.toInt()} wide, text x$text');
    expect(find.textContaining('No route in test'), findsNothing, reason: '"$name" must be checked with data in it');
    await check(name);
  }
  await t.pumpWidget(const SizedBox());
}
