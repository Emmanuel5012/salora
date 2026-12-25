import 'package:flutter_test/flutter_test.dart';
import 'package:salora_patient/models.dart';
import 'package:salora_patient/words.dart';

void main() {
  test('times are Nigerian whatever the phone is set to, across midnight too', () {
    expect(whenText('2030-01-07T09:00:00Z'), 'Monday, 7 January at 10:00');
    expect(whenText('2030-01-07T23:30:00+00:00'), 'Tuesday, 8 January at 0:30');
    expect(whenText('2030-01-07T10:00:00+01:00'), 'Monday, 7 January at 10:00');
    expect(fullDate('2026-12-31'), '31 December 2026');
    expect(whenText(null), 'Time not set');
  });

  test('open times are grouped by the Nigerian day', () {
    Slot at(String t) => Slot.fromJson({'id': t, 'starts_at': t});
    expect(byDay([at('2030-01-07T09:00:00Z'), at('2030-01-07T23:30:00Z')]).keys, [DateTime.utc(2030, 1, 7), DateTime.utc(2030, 1, 8)]);
  });

  test('phone numbers, passwords and ages follow the rules of the API', () {
    for (final ok in ['0803 123 4567', '+234 803 123 4567', '2348031234567', '(0803) 123-4567']) {
      expect(nigerianMobile(ok), '08031234567');
    }
    for (final bad in ['', '0603 123 4567', '0803 123 456', '+44 7700 900000']) {
      expect(nigerianMobile(bad), isNull);
    }
    expect(passwordProblem('short1'), isNotNull);
    expect(passwordProblem('onlyletters'), isNotNull);
    expect(passwordProblem('1234567890'), isNotNull);
    expect(passwordProblem('long enough 1'), isNull);
    expect(latestBirthDate(DateTime.utc(2026, 12, 24, 23, 30)), DateTime(2008, 12, 25));
  });

  test('an unknown status is still readable', () {
    expect(visitStatus('moved_to_ward').$1, 'Moved to ward');
    expect(paymentText('checking'), contains('Do not pay again'));
  });
}
