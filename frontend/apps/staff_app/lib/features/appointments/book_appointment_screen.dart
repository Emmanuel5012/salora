import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import 'appointment_list_screen.dart' show dayLabel;
import 'appointment_repository.dart';

/// Books an open slot for a patient: choose the patient, the facility and day, then a time. Returns true to the caller when booked.
/// Slots are a contended resource, so the server decides; a slot taken meanwhile is reported and the list reloads.
class BookAppointmentScreen extends StatefulWidget {
  const BookAppointmentScreen({super.key, this.repository, this.now, this.patient});

  final AppointmentRepository? repository;
  final DateTime Function()? now;
  final PatientSummary? patient;

  @override
  State<BookAppointmentScreen> createState() => _BookAppointmentScreenState();
}

class _BookAppointmentScreenState extends State<BookAppointmentScreen> {
  PatientSummary? _patient;
  List<FacilityInfo>? _facilities;
  String? _facility;
  late DateTime _day = (widget.now ?? DateTime.now)();
  List<SlotInfo>? _slots;
  String? _slotId;
  final _reason = TextEditingController();
  String? _error;
  bool _booking = false;
  int _loadId = 0;

  AppointmentRepository get _repo => widget.repository ?? AppointmentRepository(context.read<Session>().api);
  DateTime get _today => (widget.now ?? DateTime.now)();

  @override
  void initState() {
    super.initState();
    _patient = widget.patient;
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadFacilities());
  }

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _loadFacilities() async {
    try {
      final list = await _repo.facilities();
      if (!mounted) return;
      setState(() {
        _facilities = list;
        _facility = list.length == 1 ? list.first.id : null;
      });
      if (_facility != null) _loadSlots();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _loadSlots() async {
    final facility = _facility;
    if (facility == null) return;
    final mine = ++_loadId;
    setState(() {
      _slots = null;
      _slotId = null;
    });
    try {
      final list = await _repo.openSlots(facility, _day);
      if (mounted && mine == _loadId) setState(() => _slots = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _pickPatient() async {
    final p = await Navigator.of(context).push<PatientSummary>(MaterialPageRoute(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (p != null && mounted) setState(() => _patient = p);
  }

  Future<void> _pickDay() async {
    final today = _today;
    final d = await showDatePicker(context: context, initialDate: _day, firstDate: DateTime(today.year, today.month, today.day), lastDate: today.add(const Duration(days: 365)));
    if (d != null && mounted) {
      setState(() => _day = d);
      _loadSlots();
    }
  }

  Future<void> _book() async {
    setState(() {
      _booking = true;
      _error = null;
    });
    try {
      await _repo.book(patientId: _patient!.id, slotId: _slotId!, reason: _reason.text);
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = friendlyError(e));
      await _loadSlots();                        // the slot may have been taken meanwhile: show what is still open
    } finally {
      if (mounted) setState(() => _booking = false);
    }
  }

  String _hm(DateTime t) => '${t.toLocal().hour.toString().padLeft(2, '0')}:${t.toLocal().minute.toString().padLeft(2, '0')}';

  @override
  Widget build(BuildContext context) {
    final ready = _patient != null && _slotId != null && !_booking;
    return Scaffold(
      appBar: AppBar(title: const Text('Book an appointment')),
      body: KeepTyping(
        fields: [_reason],
        child: ScreenList(
        children: [
          const Heading('Who is coming'),
          RowCard(
            leading: _patient == null ? const ToneIcon(Icons.person_search_outlined, SaloraColors.brand) : Initials(_patient!.name, person: true),
            title: _patient == null ? 'Choose a patient' : _patient!.name,
            text: _patient == null ? null : '${_patient!.mrn} · born ${_patient!.dateOfBirth}',
            onTap: _pickPatient,
          ),
          const Heading('When'),
          if (_facilities == null && _error == null) const Center(child: CircularProgressIndicator()),
          if (_facilities != null && _facilities!.length > 1)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: DropdownButtonFormField<String>(
                value: _facility,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Facility'),
                items: [for (final f in _facilities!) DropdownMenuItem(value: f.id, child: Text(f.name))],
                onChanged: (v) {
                  setState(() => _facility = v);
                  _loadSlots();
                },
              ),
            ),
          if (_facilities != null && _facilities!.isEmpty) const Notice.info('You are not assigned to a facility, so there is nowhere to book.'),
          OutlinedButton.icon(onPressed: _pickDay, icon: const Icon(Icons.calendar_month_outlined), label: Text(dayLabel(_day, _today))),
          const SizedBox(height: 12),
          if (_facility != null && _slots == null && _error == null) const Center(child: CircularProgressIndicator()),
          if (_slots != null && _slots!.isEmpty) const Empty(icon: Icons.event_busy_outlined, title: 'No open times on this day. Try another day.'),
          if (_slots != null && _slots!.isNotEmpty) Panel(children: [const PanelTitle('Open times'), Choices(options: [for (final s in _slots!) (s.id, _hm(s.startsAt))], value: _slotId, onChanged: (v) => setState(() => _slotId = v))]),
          TextField(controller: _reason, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason (optional)')),
          const SizedBox(height: 8),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          FilledButton(onPressed: ready ? _book : null, child: Text(_booking ? 'Booking…' : 'Book')),
        ],
      )),
    );
  }
}
