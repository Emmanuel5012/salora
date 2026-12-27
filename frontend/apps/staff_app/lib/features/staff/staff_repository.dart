import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart' show serverTime;

/// Runs the staff office: rosters, leave, records of employment.
bool managesStaff(Session s) => s.has('hr') && s.can('hr.manage');

const leaveKinds = [('annual', 'Annual leave'), ('sick', 'Sick leave'), ('maternity', 'Maternity leave'), ('paternity', 'Paternity leave'), ('study', 'Study leave'), ('unpaid', 'Unpaid leave'), ('other', 'Other leave')];
const contracts = [('permanent', 'Permanent'), ('contract', 'Contract'), ('locum', 'Locum'), ('intern', 'Intern')];

/// Kinds of shift, with the hours they usually have here. The hours are only a start: they can be changed when a shift is planned.
const shiftKinds = [('day', 'Day', 8, 16), ('night', 'Night', 19, 7), ('on_call', 'On call', 8, 20), ('other', 'Other', 9, 17)];

String _word(List<(String, String)> list, String key) => list.where((t) => t.$1 == key).map((t) => t.$2).firstOrNull ?? key;
String leaveText(String kind) => _word(leaveKinds, kind);
String contractText(String kind) => _word(contracts, kind);
String shiftKindText(String kind) => shiftKinds.where((k) => k.$1 == kind).map((k) => k.$2).firstOrNull ?? kind;

String _text(Object? v) => v == null ? '' : '$v';
double _num(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;
DateTime? _time(Object? v) => DateTime.tryParse(_text(v))?.toLocal();
Map<String, dynamic> _map(Object? v) => v is Map ? Map<String, dynamic>.from(v) : const {};
List<Map<String, dynamic>> _maps(Object? v) => [for (final x in (v as List? ?? const [])) _map(x)];

/// A date without a time ("2027-03-08"), as a day in the calendar. The server may write midnight behind it, which must not turn it into the day before.
DateTime? _day(Object? v) => _text(v).length < 10 ? null : DateTime.tryParse(_text(v).substring(0, 10));

String isoDay(DateTime d) => '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
DateTime dayOf(DateTime t) => DateTime(t.year, t.month, t.day);

/// Days later in the calendar. Adding 24 hours would miss the day when the clocks change.
DateTime plusDays(DateTime d, int n) => DateTime(d.year, d.month, d.day + n);
DateTime mondayOf(DateTime t) => DateTime(t.year, t.month, t.day - (t.weekday - 1));
bool sameDay(DateTime a, DateTime b) => a.year == b.year && a.month == b.month && a.day == b.day;

const _weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

String two(int n) => n.toString().padLeft(2, '0');
String hour(DateTime t) => '${two(t.hour)}:${two(t.minute)}';

/// "Mon 8 Mar", and the year when it is not this one.
String shortDay(DateTime d, DateTime now) => '${_weekdays[d.weekday - 1]} ${d.day} ${_months[d.month - 1]}${d.year == now.year ? '' : ' ${d.year}'}';
String dayWord(DateTime d, DateTime now) => sameDay(d, now) ? 'Today' : sameDay(d, plusDays(now, 1)) ? 'Tomorrow' : sameDay(d, plusDays(now, -1)) ? 'Yesterday' : shortDay(d, now);

/// The same inside a sentence: "tomorrow", but still "Thu 4 Mar".
String dayInText(DateTime d, DateTime now) {
  final word = dayWord(d, now);
  return word.contains(RegExp(r'\d')) ? word : word.toLowerCase();
}

/// "8 Mar to 12 Mar", or one day.
String period(DateTime from, DateTime to, DateTime now) => sameDay(from, to) ? shortDay(from, now) : '${shortDay(from, from.year == to.year ? to : now)} to ${shortDay(to, now)}';
String number(num n) => n == n.roundToDouble() ? '${n.round()}' : '$n';
String days(num n) => '${number(n)} ${n == 1 ? 'day' : 'days'}';

class Shift {
  Shift(Map<String, dynamic> j)
      : id = _text(j['id']),
        membershipId = _text(j['membership_id']),
        name = _text(j['name']),
        jobTitle = _text(j['job_title']),
        facility = _text(j['facility_name']),
        starts = _time(j['starts_at'])!,
        ends = _time(j['ends_at'])!,
        kind = _text(j['kind']),
        cancelled = j['status'] == 'cancelled',
        onLeave = j['on_leave'] == true,
        cameAt = _time(j['in_at']),
        leftAt = _time(j['out_at']);

  final String id, membershipId, name, jobTitle, facility, kind;
  final DateTime starts, ends;
  final bool cancelled;

  /// Leave was approved after the shift was planned, so somebody else has to be found.
  final bool onLeave;
  final DateTime? cameAt, leftAt;

  String get hours => '${hour(starts)} to ${hour(ends)}';
}

class Person {
  Person(Map<String, dynamic> j)
      : id = _text(j['membership_id']),
        name = _text(j['name']),
        roles = [for (final r in (j['roles'] as List? ?? const [])) '$r'],
        hasRecord = j['has_profile'] == true,
        jobTitle = _text(j['job_title']),
        departmentId = _text(j['department_id']),
        department = _text(j['department']),
        contract = _text(j['employment_type']),
        since = _day(j['hired_on']),
        licenceBody = _text(j['licence_body']),
        licenceNumber = _text(j['licence_number']),
        licenceEnds = _day(j['licence_expires_on']),
        licenceOver = j['licence_expired'] == true,
        licenceSoon = j['licence_ends_soon'] == true,
        hereSince = _time(j['here_since']),
        awayUntil = _day(j['on_leave_until']),
        next = j['next_shift'] == null ? null : Shift(_map(j['next_shift'])),
        places = {for (final f in _maps(j['facilities'])) _text(f['id']): _text(f['name'])},
        isYou = j['is_you'] == true;

  final String id, name, jobTitle, departmentId, department, contract, licenceBody, licenceNumber;
  final List<String> roles;
  final bool hasRecord, licenceOver, licenceSoon, isYou;
  final DateTime? since, licenceEnds, hereSince, awayUntil;
  final Shift? next;
  final Map<String, String> places;

  /// What somebody does here: the job title when there is one, else the role they sign in with.
  String get work => jobTitle.isNotEmpty ? jobTitle : roles.join(', ');
}

/// What somebody may take of one kind of leave in a year, in working days.
class Allowance {
  Allowance(this.kind, Map<String, dynamic> j) : allowed = _num(j['allowed']), approved = _num(j['approved']), pending = _num(j['pending']), left = _num(j['remaining']);

  final String kind;
  final double allowed, approved, pending, left;
}

class Leave {
  Leave(Map<String, dynamic> j)
      : id = _text(j['id']),
        membershipId = _text(j['membership_id']),
        name = _text(j['name']),
        kind = _text(j['type']),
        from = _day(j['starts_on'])!,
        to = _day(j['ends_on'])!,
        reason = _text(j['reason']),
        status = _text(j['status']),
        note = _text(j['decision_note']),
        decidedBy = _text(j['decided_by_name']),
        decidedAt = _time(j['decided_at']),
        askedAt = _time(j['created_at']),
        workingDays = _num(j['working_days']).round(),
        clashes = _num(j['clashing_shifts']).round(),
        mine = j['mine'] == true,
        allowance = j['allowance'] == null ? null : Allowance(_text(j['type']), _map(j['allowance']));

  final String id, membershipId, name, kind, reason, status, note, decidedBy;
  final DateTime from, to;
  final DateTime? decidedAt, askedAt;
  final int workingDays, clashes;
  final bool mine;

  /// Only while it waits for a decision. The days asked for are taken off already.
  final Allowance? allowance;

  bool covers(DateTime day) => !dayOf(day).isBefore(from) && !dayOf(day).isAfter(to);
}

typedef Here = ({String membershipId, String name, DateTime since});
typedef Away = ({String membershipId, String name, DateTime? until});

/// Today at a place.
class StaffDay {
  StaffDay(Map<String, dynamic> j)
      : planned = [for (final s in _maps(j['planned'])) Shift(s)],
        alsoHere = [for (final h in _maps(j['also_here'])) (membershipId: _text(h['membership_id']), name: _text(h['name']), since: _time(h['in_at'])!)],
        away = [for (final a in _maps(j['on_leave'])) (membershipId: _text(a['membership_id']), name: _text(a['name']), until: _day(a['until']))];

  final List<Shift> planned;
  final List<Here> alsoHere;
  final List<Away> away;

  int get here => planned.where((s) => s.cameAt != null && s.leftAt == null).length + alsoHere.length;

  /// Their shift has begun and they have not clocked in.
  List<Shift> missing(DateTime now) => [for (final s in planned) if (s.cameAt == null && !s.starts.isAfter(now) && s.ends.isAfter(now)) s];
}

class Course {
  Course(Map<String, dynamic> j) : id = _text(j['id']), name = _text(j['name']), months = _num(j['validity_months']).round(), needed = j['mandatory'] == true, active = j['is_active'] != false;

  final String id, name;

  /// How long a certificate holds; 0 is for ever.
  final int months;
  final bool needed, active;
}

class Certificate {
  Certificate(Map<String, dynamic> j) : courseId = _text(j['course_id']), course = _text(j['course']), done = _day(j['completed_on']), ends = _day(j['expires_on']), number = _text(j['certificate_ref']), over = j['status'] == 'expired', soon = j['status'] == 'expiring';

  final String courseId, course, number;
  final DateTime? done, ends;

  /// It has ended, or it will within the time it takes to renew one.
  final bool over, soon;
}

/// Somebody who has not done a course everybody needs, or whose certificate has ended or soon will.
class TrainingGap {
  TrainingGap(Map<String, dynamic> j) : membershipId = _text(j['membership_id']), name = _text(j['name']), courseId = _text(j['course_id']), course = _text(j['course']), status = _text(j['status']), ends = _day(j['expires_on']);

  final String membershipId, name, courseId, course, status;
  final DateTime? ends;
}

class Appraisal {
  Appraisal(Map<String, dynamic> j)
      : id = _text(j['id']),
        membershipId = _text(j['membership_id']),
        name = _text(j['name']),
        by = _text(j['appraiser_name']),
        from = _day(j['period_start'])!,
        to = _day(j['period_end'])!,
        ratings = {for (final e in _map(j['ratings']).entries) e.key: _num(e.value).round()},
        overall = j['overall'] == null ? null : _num(j['overall']),
        strengths = _text(j['strengths']),
        improve = _text(j['improvement_areas']),
        goals = _text(j['goals']),
        status = _text(j['status']),
        submittedAt = _time(j['submitted_at']),
        readAt = _time(j['acknowledged_at']),
        comment = _text(j['staff_comment']);

  final String id, membershipId, name, by, strengths, improve, goals, status, comment;
  final DateTime from, to;
  final Map<String, int> ratings;
  final double? overall;
  final DateTime? submittedAt, readAt;
}

typedef Holiday = ({String id, DateTime day, String name});
typedef Clocked = ({bool came, DateTime at, String facility});

/// Whether somebody is clocked in, and their last two weeks.
class MyClock {
  MyClock(Map<String, dynamic> j)
      : since = _time(j['here_since']),
        facilityId = _text(j['facility_id']),
        events = [for (final e in _maps(j['events'])) (came: e['event'] == 'in', at: _time(e['occurred_at'])!, facility: _text(e['facility_name']))];

  final DateTime? since;
  final String facilityId;
  final List<Clocked> events;
}

/// Monday to Friday, less the public holidays: the days leave is counted in. The server counts again when the request is sent.
int workingDays(DateTime from, DateTime to, Iterable<Holiday> holidays) {
  final free = {for (final h in holidays) isoDay(h.day)};
  var n = 0;
  for (var d = dayOf(from); !d.isAfter(to); d = plusDays(d, 1)) {
    if (d.weekday <= 5 && !free.contains(isoDay(d))) n++;
  }
  return n;
}

class StaffRepository {
  StaffRepository(this.api);

  final ApiClient api;

  Future<List<Map<String, dynamic>>> _rows(String path, [Map<String, String>? query]) async => _maps((await api.get(path, query: query))['data']);
  Future<Map<String, dynamic>> _one(String path, [Map<String, String>? query]) async => _map((await api.get(path, query: query))['data']);

  // ---- the staff office

  Future<StaffDay> today([String? facilityId]) async => StaffDay(await _one('hr/today', {if (facilityId != null) 'facility_id': facilityId}));
  Future<List<Person>> people() async => [for (final p in await _rows('hr/staff')) Person(p)];
  Future<Person> person(String id) async => Person(await _one('hr/staff/$id'));

  Future<void> saveRecord(String id, {required String jobTitle, required String contract, String departmentId = '', DateTime? since, String body = '', String number = '', DateTime? licenceEnds}) => api.put('hr/staff/$id/profile', body: {
        'job_title': jobTitle.trim(), 'employment_type': contract, 'department_id': departmentId.isEmpty ? null : departmentId, 'hired_on': since == null ? null : isoDay(since),
        'licence_body': body.trim().isEmpty ? null : body.trim(), 'licence_number': number.trim().isEmpty ? null : number.trim(), 'licence_expires_on': licenceEnds == null ? null : isoDay(licenceEnds),
      });

  Future<Map<String, String>> departments() async => {for (final d in await _rows('departments')) if (d['is_active'] != false) _text(d['id']): _text(d['name'])};

  /// Shifts that touch the days from [from] up to and without [until].
  Future<List<Shift>> shifts({String? facilityId, String? personId, required DateTime from, DateTime? until}) async => (await roster(facilityId: facilityId, personId: personId, from: from, until: until)).$1;

  /// The shifts, and whether there are more than could be sent.
  Future<(List<Shift>, bool)> roster({String? facilityId, String? personId, required DateTime from, DateTime? until}) async {
    final res = await api.get('hr/shifts', query: {
      'status': 'planned',
      if (facilityId != null) 'facility_id': facilityId,
      if (personId != null) 'membership_id': personId,
      'from': serverTime(from),
      if (until != null) 'to': serverTime(until.subtract(const Duration(seconds: 1))),
    });
    return ([for (final s in _maps(res['data'])) Shift(s)], res['more'] == true);
  }

  /// The same hours on several days. Gives back how many were planned, and the days that were not possible with the reason.
  Future<(int, List<(DateTime, String)>)> plan({required String facilityId, required String personId, required String kind, required List<(DateTime, DateTime)> times}) async {
    final d = _map((await api.post('hr/shifts/plan', body: {
      'facility_id': facilityId, 'membership_id': personId, 'kind': kind, 'times': [for (final (from, to) in times) {'starts_at': from.toUtc().toIso8601String(), 'ends_at': to.toUtc().toIso8601String()}],
    }))['data']);
    return (_num(d['planned']).round(), [for (final r in _maps(d['refused'])) (_time(r['starts_at'])!, _text(r['code']))]);
  }

  Future<void> cancelShift(String id) => api.post('hr/shifts/$id/cancel');

  Future<List<Leave>> leave({String? status, String? personId, DateTime? from}) async =>
      [for (final l in await _rows('hr/leave-requests', {if (status != null) 'status': status, if (personId != null) 'membership_id': personId, if (from != null) 'from': isoDay(from)})) Leave(l)];

  Future<void> decide(String id, {required bool approve, String note = ''}) =>
      api.post('hr/leave-requests/$id/decision', body: {'decision': approve ? 'approve' : 'reject', if (note.trim().isNotEmpty) 'note': note.trim()});

  List<Allowance> _allowances(Map<String, dynamic> d) => [for (final e in _map(d['balances']).entries) Allowance(e.key, _map(e.value))]..sort((a, b) => _order(a.kind) - _order(b.kind));
  int _order(String kind) => leaveKinds.indexWhere((k) => k.$1 == kind);

  Future<List<Allowance>> allowances(String personId, int year) async => _allowances(await _one('hr/staff/$personId/leave-balance', {'year': '$year'}));
  Future<void> setAllowances(String personId, int year, Map<String, num> days) => api.put('hr/staff/$personId/leave-entitlements', body: {'year': year, 'allowances': days});

  Future<List<Holiday>> holidays(int year) async => [for (final h in await _rows('hr/public-holidays', {'year': '$year'})) (id: _text(h['id']), day: _day(h['holiday_date'])!, name: _text(h['name']))];
  Future<void> addHoliday(DateTime day, String name) => api.post('hr/public-holidays', body: {'holiday_date': isoDay(day), 'name': name.trim()});
  Future<void> removeHoliday(String id) => api.delete('hr/public-holidays/$id');

  Future<List<Course>> courses() async => [for (final c in await _rows('hr/training-courses')) Course(c)];
  Future<void> addCourse({required String name, int? months, required bool needed}) => api.post('hr/training-courses', body: {'name': name.trim(), 'validity_months': months, 'mandatory': needed});
  Future<void> changeCourse(String id, {int? months, required bool needed, required bool active}) => api.patch('hr/training-courses/$id', body: {'validity_months': months, 'mandatory': needed, 'is_active': active});
  Future<List<Certificate>> training(String personId) async => [for (final c in await _rows('hr/staff/$personId/training')) Certificate(c)];
  Future<void> addTraining(String personId, {required String courseId, required DateTime done, String number = ''}) =>
      api.post('hr/staff/$personId/training', body: {'course_id': courseId, 'completed_on': isoDay(done), if (number.trim().isNotEmpty) 'certificate_ref': number.trim()});
  Future<List<TrainingGap>> gaps() async => [for (final g in _maps((await _one('hr/training/compliance'))['gaps'])) TrainingGap(g)];

  Future<List<Appraisal>> appraisals({String? personId}) async => [for (final a in await _rows('hr/appraisals', {if (personId != null) 'membership_id': personId})) Appraisal(a)];
  Future<Appraisal> startAppraisal(String personId, DateTime from, DateTime to) async => Appraisal(_map((await api.post('hr/staff/$personId/appraisals', body: {'period_start': isoDay(from), 'period_end': isoDay(to)}))['data']));
  Future<void> saveAppraisal(String id, {required Map<String, int> ratings, required String strengths, required String improve, required String goals}) =>
      api.patch('hr/appraisals/$id', body: {if (ratings.isNotEmpty) 'ratings': ratings, 'strengths': _orNull(strengths), 'improvement_areas': _orNull(improve), 'goals': _orNull(goals)});
  Future<void> submitAppraisal(String id) => api.post('hr/appraisals/$id/submit');

  String? _orNull(String t) => t.trim().isEmpty ? null : t.trim();

  // ---- everybody, about their own work

  Future<List<Shift>> myShifts() async => [for (final s in await _rows('my/shifts')) Shift(s)];
  Future<List<Leave>> myLeave() async => [for (final l in await _rows('my/leave')) Leave(l)];
  Future<void> askLeave({required String kind, required DateTime from, required DateTime to, String reason = ''}) =>
      api.post('my/leave', body: {'type': kind, 'starts_on': isoDay(from), 'ends_on': isoDay(to), if (reason.trim().isNotEmpty) 'reason': reason.trim()});
  Future<void> takeBack(String leaveId) => api.post('my/leave/$leaveId/cancel');
  Future<List<Allowance>> myAllowances(int year) async => _allowances(await _one('my/leave/balance', {'year': '$year'}));
  Future<MyClock> myClock() async => MyClock(await _one('my/attendance'));
  Future<void> clock(String facilityId, {required bool come}) => api.post('my/attendance', body: {'facility_id': facilityId, 'event': come ? 'in' : 'out'});
  Future<List<Certificate>> myTraining() async => [for (final c in await _rows('my/training')) Certificate(c)];
  Future<List<Appraisal>> myAppraisals() async => [for (final a in await _rows('my/appraisals')) Appraisal(a)];
  Future<void> acknowledge(String id, String comment) => api.post('my/appraisals/$id/acknowledge', body: {if (comment.trim().isNotEmpty) 'comment': comment.trim()});
}
