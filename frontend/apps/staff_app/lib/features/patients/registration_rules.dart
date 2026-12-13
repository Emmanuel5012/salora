/// Checks a new-patient form the way the server will, so a mistake is caught while the person is still with the patient.
/// Returns a plain-words problem, or null when it is fine. Shared by online and offline registration.
String? checkNewPatient({required String firstName, required String lastName, required String dateOfBirth, required String sex, DateTime? now}) {
  if (firstName.trim().isEmpty) return 'Enter the first name.';
  if (lastName.trim().isEmpty) return 'Enter the last name.';
  final dob = DateTime.tryParse(dateOfBirth.trim());
  if (dob == null || dateOfBirth.trim().length != 10) return 'Enter the date of birth as year-month-day, for example 1990-04-23.';
  if (dob.isAfter(now ?? DateTime.now())) return 'The date of birth cannot be in the future.';
  if (dob.year < 1900) return 'Check the date of birth: it is before 1900.';
  if (!const ['male', 'female', 'other', 'unknown'].contains(sex)) return 'Choose male, female, other or unknown.';
  return null;
}
