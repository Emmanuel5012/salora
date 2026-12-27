import 'app_localizations.dart';

/// The translations for English (`en`).
class AppLocalizationsEn extends AppLocalizations {
  AppLocalizationsEn([String locale = 'en']) : super(locale);

  @override
  String get appTitle => 'Salora Staff';

  @override
  String homeHello(String name) {
    return 'Hello, $name';
  }

  @override
  String get patients => 'Patients';

  @override
  String get patientsHint => 'Search by name, MRN or phone number';

  @override
  String get appointments => 'Appointments';

  @override
  String get queues => 'Queues';

  @override
  String get billing => 'Billing';

  @override
  String get billingHint => 'Invoices and payments';

  @override
  String get pharmacy => 'Pharmacy';

  @override
  String get pharmacyHint => 'Check and dispense prescriptions';

  @override
  String get phones => 'Phones';

  @override
  String get phonesHint => 'Approve or remove phones used offline';

  @override
  String get referrals => 'Referrals';

  @override
  String get referralsHint => 'Letters sent to and received from other facilities';

  @override
  String get counterSales => 'Counter sales';

  @override
  String get counterSalesHint => 'Over-the-counter sales and receipts';

  @override
  String get insurance => 'Insurance';

  @override
  String get insuranceHint => 'Claims and pre-authorizations';

  @override
  String get signOut => 'Sign out';

  @override
  String get switchOrganization => 'Switch organization';

  @override
  String get noScreens => 'Your role has no screens in this app yet. More are coming.';

  @override
  String get useBiometric => 'Use fingerprint or face';

  @override
  String get appointmentsHint => 'Book, confirm and check in';

  @override
  String get queuesHint => 'Who is waiting, called and in service';

  @override
  String get sectionCare => 'Patients and care';

  @override
  String get sectionMoney => 'Payments';

  @override
  String get sectionHospital => 'Running the hospital';

  @override
  String get sectionPhones => 'Phones and offline work';

  @override
  String get home => 'Home';

  @override
  String get criticalResults => 'Critical results';

  @override
  String get criticalResultsHint => 'Dangerous values that need someone now';

  @override
  String get laboratory => 'Laboratory';

  @override
  String get laboratoryHint => 'Samples, results and checks';

  @override
  String get emergency => 'Emergency';

  @override
  String get emergencyHint => 'Who arrived, triage and treatment';

  @override
  String get radiology => 'Radiology';

  @override
  String get radiologyHint => 'X-rays, scans and reports';

  @override
  String get wards => 'Wards';

  @override
  String get wardsHint => 'Beds, medicines, rounds and handovers';

  @override
  String get inventory => 'Inventory';

  @override
  String get inventoryHint => 'Stock, orders and suppliers';

  @override
  String get staff => 'Staff';

  @override
  String get staffHint => 'Who is here, roster, leave and training';

  @override
  String get reports => 'Reports';

  @override
  String get reportsHint => 'Activity, care, money and the books';

  @override
  String get theatre => 'Operating theatre';

  @override
  String get theatreHint => 'Operations, safety checks and recovery';

  @override
  String get myWork => 'My work';

  @override
  String get myWorkHint => 'Clock in, shifts, leave and training';

  @override
  String get sectionYou => 'For you';
}
