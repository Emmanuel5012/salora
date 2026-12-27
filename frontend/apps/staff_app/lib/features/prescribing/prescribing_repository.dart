import '../../core/api_client.dart';
import '../../core/session.dart';

/// Who may prescribe, stop a medicine, and change what they wrote. The server has the same rule, and checks where somebody works as well.
bool prescribes(Session s) => s.can('prescriptions.write');

int? _int(Object? v) => v is num ? v.toInt() : int.tryParse('$v');
double? _number(Object? v) => v is num ? v.toDouble() : double.tryParse('$v');
String _text(Object? v) => v == null ? '' : '$v';
DateTime? _time(Object? v) => v == null ? null : DateTime.tryParse('$v')?.toLocal();
Map<String, dynamic> _map(Object? v) => v is Map ? Map<String, dynamic>.from(v) : const {};
List<Map<String, dynamic>> _list(Object? v) => [for (final x in (v as List? ?? const [])) Map<String, dynamic>.from(x as Map)];

/// "7", not "7.0".
String amount(double n) => n == n.roundToDouble() ? '${n.toInt()}' : '$n';

/// A medicine on the hospital's own list.
class Product {
  Product({required this.id, required this.name, this.brand = '', this.form = '', this.strength = '', this.route = '', this.controlled = false});

  factory Product.fromJson(Map<String, dynamic> j) =>
      Product(id: _text(j['id']), name: _text(j['generic_name']), brand: _text(j['brand_name']), form: _text(j['form']), strength: _text(j['strength']), route: _text(j['default_route']), controlled: j['is_controlled'] == true);

  final String id, name, brand, form, strength, route;
  final bool controlled;

  /// What is written on the prescription. The strength belongs to it: "1 tablet" says nothing without it.
  String get written => [name, if (strength.isNotEmpty && !name.contains(strength)) strength].join(' ');
  String get label => [written, if (form.isNotEmpty && form != 'other') form].join(', ');
}

/// One medicine as it is sent to the server.
class NewItem {
  const NewItem({required this.name, required this.dose, required this.route, required this.frequency, this.productId, this.days, this.quantity, this.instructions = ''});

  final String name, dose, route, frequency, instructions;
  final String? productId;
  final int? days;
  final double? quantity;

  Map<String, dynamic> toJson() => {
        'medication_name': name,
        if (productId != null) 'medication_id': productId,
        'dose': dose.trim(),
        'route': route,
        'frequency': frequency.trim(),
        if (days != null) 'duration_days': days,
        if (quantity != null) 'quantity': quantity,
        if (instructions.trim().isNotEmpty) 'instructions': instructions.trim(),
      };
}

/// What a check found before the prescription was written. The doctor changes the prescription, or says why it is right.
enum Check {
  allergy('allergy_conflict', 'allergy_override_reason'),
  alreadyTaking('duplicate_therapy', 'duplicate_override_reason'),
  interaction('interaction_contraindicated', 'interaction_override_reason');

  const Check(this.code, this.answer);

  final String code, answer;

  static Check? of(ApiException e) => values.where((c) => c.code == e.code).firstOrNull;

  String get title => switch (this) { allergy => 'The patient is allergic to this', alreadyTaking => 'The patient already takes this', interaction => 'These medicines must not be taken together' };

  /// The server's findings in words, one line each.
  List<String> found(ApiException e) => switch (this) {
        allergy => [for (final c in _list(e.details?['conflicts'])) '${_text(c['medication'])}: recorded allergy to ${_text(c['allergen'])} (${_text(c['severity']).replaceAll('_', ' ')})'],
        alreadyTaking => [for (final d in _list(e.details?['duplicates'])) '${_text(d['medication'])}: on ${_text(d['prescription_number']).isEmpty ? 'another prescription' : _text(d['prescription_number'])}, still running'],
        interaction => [for (final i in _list(e.details?['interactions'])) interactionText(i)],
      };
}

/// "Warfarin with Ibuprofen (taken now): bleeding". The server marks what the patient already takes, and numbers the items of the prescription.
String interactionText(Map<String, dynamic> i) {
  final drugs = [for (final d in (i['drugs'] as List? ?? const [])) '$d'.replaceFirst(RegExp(r'#\d+$'), '').replaceFirst(' (current)', ' (taken now)')];
  return '${drugs.join(' with ')}: ${_text(i['description'])}';
}

class OrderItem {
  OrderItem({required this.id, required this.name, this.productId, this.dose = '', this.route = '', this.frequency = '', this.instructions = '', this.unit = '', this.days, this.quantity, this.dispensed = 0, this.controlled = false, this.current = false, this.stoppedAt, this.stoppedBy = '', this.stopReason = ''});

  factory OrderItem.fromJson(Map<String, dynamic> j) => OrderItem(
        id: _text(j['id']), name: _text(j['medication_name']), productId: j['medication_id'] as String?, dose: _text(j['dose']), route: _text(j['route']), frequency: _text(j['frequency']), instructions: _text(j['instructions']), unit: _text(j['unit']),
        days: _int(j['duration_days']), quantity: _number(j['quantity']), dispensed: _number(j['dispensed']) ?? 0, controlled: j['is_controlled'] == true, current: j['is_current'] == true,
        stoppedAt: _time(j['stopped_at']), stoppedBy: _text(j['stopped_by_name']), stopReason: _text(j['stop_reason']),
      );

  final String id, name, dose, route, frequency, instructions, unit, stoppedBy, stopReason;
  final String? productId;
  final int? days;
  final double? quantity;
  final double dispensed;
  final bool controlled;

  /// Being taken now, as far as the prescription says.
  final bool current;
  final DateTime? stoppedAt;

  bool get stopped => stoppedAt != null;
}

/// A prescription as the people who treat the patient see it.
class Order {
  Order({required this.id, required this.number, required this.status, required this.items, this.visitId = '', this.by = '', this.at, this.validUntil, this.expired = false, this.cancelReason = '', this.rejectedBecause = '', this.replaces = '', this.repeatsLeft = 0, this.repeatEvery, this.overrides = const [], this.allowed = const {}, this.warnings = const []});

  factory Order.fromJson(Map<String, dynamic> j) => Order(
        id: _text(j['id']), number: _text(j['prescription_number']), status: _text(j['status']), visitId: _text(j['encounter_id']), items: [for (final i in _list(j['items'])) OrderItem.fromJson(i)], by: _text(j['prescriber_name']), at: _time(j['created_at']), validUntil: _time(j['valid_until']),
        expired: j['expired'] == true, cancelReason: _text(j['cancel_reason']), rejectedBecause: _text(j['rejected_because']), replaces: _text(j['replaces_number']), repeatsLeft: _int(j['repeats_left']) ?? 0, repeatEvery: _int(j['repeat_interval_days']),
        overrides: [for (final c in Check.values) if (_text(j[c.answer]).isNotEmpty) (check: c, reason: _text(j[c.answer]))],
        allowed: {for (final e in _map(j['allowed']).entries) if (e.value == true) e.key},
        warnings: [for (final w in _list(j['screening_warnings'])) '${interactionText(w)} (${_text(w['severity'])})'],
      );

  final String id, number, status, visitId, by, cancelReason, rejectedBecause, replaces;
  final List<OrderItem> items;
  final DateTime? at, validUntil;
  final bool expired;

  /// How often the pharmacy may still give the same again, and the days between.
  final int repeatsLeft;
  final int? repeatEvery;

  /// Where the doctor went on although a check had found something, and why.
  final List<({Check check, String reason})> overrides;

  /// What this person may do with it: cancel, revise, stop, repeat, or write it again after it was refused.
  final Set<String> allowed;

  /// Lesser interactions the checks found. They did not stop the prescription, but the doctor has to know.
  final List<String> warnings;

  String get title => number.isEmpty ? 'Prescription' : number;
  String get medicines => items.map((i) => i.name).join(', ');
}

/// Where a prescription belongs: a visit, or a stay in hospital.
sealed class PrescribeFor {
  const PrescribeFor(this.id);

  final String id;
}

class ForVisit extends PrescribeFor {
  const ForVisit(super.id);
}

class ForStay extends PrescribeFor {
  const ForStay(super.id);
}

class PrescribingRepository {
  PrescribingRepository(this.api);

  final ApiClient api;

  Order _order(Map<String, dynamic> res) => Order.fromJson(_map(res['data']));

  Future<List<Product>> products(String words) async => [for (final m in _list((await api.get('medications', query: {'q': words.trim()}))['data'])) if (m['is_active'] != false) Product.fromJson(m)];

  Future<List<Order>> of(String patientId) async => [for (final p in _list((await api.get('patients/$patientId/prescriptions'))['data'])) Order.fromJson(p)];

  Future<Order> order(String id) async => _order(await api.get('prescriptions/$id'));

  /// [answers] says why the prescription is right although a check found something.
  Future<Order> prescribe(PrescribeFor place, List<NewItem> items, {Map<Check, String> answers = const {}, int repeats = 0, int? every}) async =>
      _order(await api.post(place is ForStay ? 'admissions/${place.id}/prescriptions' : 'encounters/${place.id}/prescriptions', body: _body(items, answers, repeats, every)));

  /// Writes a new prescription instead of [id], which is cancelled in the same step.
  Future<Order> change(String id, List<NewItem> items, {required String reason, Map<Check, String> answers = const {}, int repeats = 0, int? every}) async =>
      _order(await api.post('prescriptions/$id/revise', body: {..._body(items, answers, repeats, every), 'reason': reason.trim()}));

  Map<String, dynamic> _body(List<NewItem> items, Map<Check, String> answers, int repeats, int? every) => {
        'items': [for (final i in items) i.toJson()],
        for (final a in answers.entries) a.key.answer: a.value.trim(),
        if (repeats > 0) 'repeats_allowed': repeats,
        if (repeats > 0 && every != null) 'repeat_interval_days': every,
      };

  Future<void> cancel(String id, String reason) => api.post('prescriptions/$id/cancel', body: {'reason': reason});

  Future<void> stop(String itemId, String reason) => api.post('prescription-items/$itemId/stop', body: {'reason': reason});

  Future<Order> repeat(String id, {Map<Check, String> answers = const {}}) async => _order(await api.post('prescriptions/$id/repeat', body: {for (final a in answers.entries) a.key.answer: a.value.trim()}));
}
