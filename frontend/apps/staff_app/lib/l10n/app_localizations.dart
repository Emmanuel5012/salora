import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/intl.dart' as intl;

import 'app_localizations_en.dart';
import 'app_localizations_ha.dart';
import 'app_localizations_ig.dart';
import 'app_localizations_yo.dart';

/// Callers can lookup localized strings with an instance of AppLocalizations
/// returned by `AppLocalizations.of(context)`.
///
/// Applications need to include `AppLocalizations.delegate()` in their app's
/// `localizationDelegates` list, and the locales they support in the app's
/// `supportedLocales` list. For example:
///
/// ```dart
/// import 'l10n/app_localizations.dart';
///
/// return MaterialApp(
///   localizationsDelegates: AppLocalizations.localizationsDelegates,
///   supportedLocales: AppLocalizations.supportedLocales,
///   home: MyApplicationHome(),
/// );
/// ```
///
/// ## Update pubspec.yaml
///
/// Please make sure to update your pubspec.yaml to include the following
/// packages:
///
/// ```yaml
/// dependencies:
///   # Internationalization support.
///   flutter_localizations:
///     sdk: flutter
///   intl: any # Use the pinned version from flutter_localizations
///
///   # Rest of dependencies
/// ```
///
/// ## iOS Applications
///
/// iOS applications define key application metadata, including supported
/// locales, in an Info.plist file that is built into the application bundle.
/// To configure the locales supported by your app, you’ll need to edit this
/// file.
///
/// First, open your project’s ios/Runner.xcworkspace Xcode workspace file.
/// Then, in the Project Navigator, open the Info.plist file under the Runner
/// project’s Runner folder.
///
/// Next, select the Information Property List item, select Add Item from the
/// Editor menu, then select Localizations from the pop-up menu.
///
/// Select and expand the newly-created Localizations item then, for each
/// locale your application supports, add a new item and select the locale
/// you wish to add from the pop-up menu in the Value field. This list should
/// be consistent with the languages listed in the AppLocalizations.supportedLocales
/// property.
abstract class AppLocalizations {
  AppLocalizations(String locale) : localeName = intl.Intl.canonicalizedLocale(locale.toString());

  final String localeName;

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations)!;
  }

  static const LocalizationsDelegate<AppLocalizations> delegate = _AppLocalizationsDelegate();

  /// A list of this localizations delegate along with the default localizations
  /// delegates.
  ///
  /// Returns a list of localizations delegates containing this delegate along with
  /// GlobalMaterialLocalizations.delegate, GlobalCupertinoLocalizations.delegate,
  /// and GlobalWidgetsLocalizations.delegate.
  ///
  /// Additional delegates can be added by appending to this list in
  /// MaterialApp. This list does not have to be used at all if a custom list
  /// of delegates is preferred or required.
  static const List<LocalizationsDelegate<dynamic>> localizationsDelegates = <LocalizationsDelegate<dynamic>>[
    delegate,
    GlobalMaterialLocalizations.delegate,
    GlobalCupertinoLocalizations.delegate,
    GlobalWidgetsLocalizations.delegate,
  ];

  /// A list of this localizations delegate's supported locales.
  static const List<Locale> supportedLocales = <Locale>[
    Locale('en'),
    Locale('ha'),
    Locale('ig'),
    Locale('yo')
  ];

  /// No description provided for @appTitle.
  ///
  /// In en, this message translates to:
  /// **'Salora Staff'**
  String get appTitle;

  /// No description provided for @homeHello.
  ///
  /// In en, this message translates to:
  /// **'Hello, {name}'**
  String homeHello(String name);

  /// No description provided for @patients.
  ///
  /// In en, this message translates to:
  /// **'Patients'**
  String get patients;

  /// No description provided for @patientsHint.
  ///
  /// In en, this message translates to:
  /// **'Search by name, MRN or phone number'**
  String get patientsHint;

  /// No description provided for @appointments.
  ///
  /// In en, this message translates to:
  /// **'Appointments'**
  String get appointments;

  /// No description provided for @queues.
  ///
  /// In en, this message translates to:
  /// **'Queues'**
  String get queues;

  /// No description provided for @billing.
  ///
  /// In en, this message translates to:
  /// **'Billing'**
  String get billing;

  /// No description provided for @billingHint.
  ///
  /// In en, this message translates to:
  /// **'Invoices and payments'**
  String get billingHint;

  /// No description provided for @pharmacy.
  ///
  /// In en, this message translates to:
  /// **'Pharmacy'**
  String get pharmacy;

  /// No description provided for @pharmacyHint.
  ///
  /// In en, this message translates to:
  /// **'Check and dispense prescriptions'**
  String get pharmacyHint;

  /// No description provided for @phones.
  ///
  /// In en, this message translates to:
  /// **'Phones'**
  String get phones;

  /// No description provided for @phonesHint.
  ///
  /// In en, this message translates to:
  /// **'Approve or remove phones used offline'**
  String get phonesHint;

  /// No description provided for @referrals.
  ///
  /// In en, this message translates to:
  /// **'Referrals'**
  String get referrals;

  /// No description provided for @referralsHint.
  ///
  /// In en, this message translates to:
  /// **'Letters sent to and received from other facilities'**
  String get referralsHint;

  /// No description provided for @counterSales.
  ///
  /// In en, this message translates to:
  /// **'Counter sales'**
  String get counterSales;

  /// No description provided for @counterSalesHint.
  ///
  /// In en, this message translates to:
  /// **'Over-the-counter sales and receipts'**
  String get counterSalesHint;

  /// No description provided for @insurance.
  ///
  /// In en, this message translates to:
  /// **'Insurance'**
  String get insurance;

  /// No description provided for @insuranceHint.
  ///
  /// In en, this message translates to:
  /// **'Claims and pre-authorizations'**
  String get insuranceHint;

  /// No description provided for @signOut.
  ///
  /// In en, this message translates to:
  /// **'Sign out'**
  String get signOut;

  /// No description provided for @switchOrganization.
  ///
  /// In en, this message translates to:
  /// **'Switch organization'**
  String get switchOrganization;

  /// No description provided for @noScreens.
  ///
  /// In en, this message translates to:
  /// **'Your role has no screens in this app yet. More are coming.'**
  String get noScreens;

  /// No description provided for @useBiometric.
  ///
  /// In en, this message translates to:
  /// **'Use fingerprint or face'**
  String get useBiometric;

  /// No description provided for @appointmentsHint.
  ///
  /// In en, this message translates to:
  /// **'Book, confirm and check in'**
  String get appointmentsHint;

  /// No description provided for @queuesHint.
  ///
  /// In en, this message translates to:
  /// **'Who is waiting, called and in service'**
  String get queuesHint;

  /// No description provided for @sectionCare.
  ///
  /// In en, this message translates to:
  /// **'Patients and care'**
  String get sectionCare;

  /// No description provided for @sectionMoney.
  ///
  /// In en, this message translates to:
  /// **'Payments'**
  String get sectionMoney;

  /// No description provided for @sectionHospital.
  ///
  /// In en, this message translates to:
  /// **'Running the hospital'**
  String get sectionHospital;

  /// No description provided for @sectionPhones.
  ///
  /// In en, this message translates to:
  /// **'Phones and offline work'**
  String get sectionPhones;

  /// No description provided for @home.
  ///
  /// In en, this message translates to:
  /// **'Home'**
  String get home;

  /// No description provided for @criticalResults.
  ///
  /// In en, this message translates to:
  /// **'Critical results'**
  String get criticalResults;

  /// No description provided for @criticalResultsHint.
  ///
  /// In en, this message translates to:
  /// **'Dangerous values that need someone now'**
  String get criticalResultsHint;

  /// No description provided for @laboratory.
  ///
  /// In en, this message translates to:
  /// **'Laboratory'**
  String get laboratory;

  /// No description provided for @laboratoryHint.
  ///
  /// In en, this message translates to:
  /// **'Samples, results and checks'**
  String get laboratoryHint;

  /// No description provided for @emergency.
  ///
  /// In en, this message translates to:
  /// **'Emergency'**
  String get emergency;

  /// No description provided for @emergencyHint.
  ///
  /// In en, this message translates to:
  /// **'Who arrived, triage and treatment'**
  String get emergencyHint;

  /// No description provided for @radiology.
  ///
  /// In en, this message translates to:
  /// **'Radiology'**
  String get radiology;

  /// No description provided for @radiologyHint.
  ///
  /// In en, this message translates to:
  /// **'X-rays, scans and reports'**
  String get radiologyHint;

  /// No description provided for @wards.
  ///
  /// In en, this message translates to:
  /// **'Wards'**
  String get wards;

  /// No description provided for @wardsHint.
  ///
  /// In en, this message translates to:
  /// **'Beds, medicines, rounds and handovers'**
  String get wardsHint;

  /// No description provided for @inventory.
  ///
  /// In en, this message translates to:
  /// **'Inventory'**
  String get inventory;

  /// No description provided for @inventoryHint.
  ///
  /// In en, this message translates to:
  /// **'Stock, orders and suppliers'**
  String get inventoryHint;

  /// No description provided for @staff.
  ///
  /// In en, this message translates to:
  /// **'Staff'**
  String get staff;

  /// No description provided for @staffHint.
  ///
  /// In en, this message translates to:
  /// **'Who is here, roster, leave and training'**
  String get staffHint;

  /// No description provided for @reports.
  ///
  /// In en, this message translates to:
  /// **'Reports'**
  String get reports;

  /// No description provided for @reportsHint.
  ///
  /// In en, this message translates to:
  /// **'Activity, care, money and the books'**
  String get reportsHint;

  /// No description provided for @theatre.
  ///
  /// In en, this message translates to:
  /// **'Operating theatre'**
  String get theatre;

  /// No description provided for @theatreHint.
  ///
  /// In en, this message translates to:
  /// **'Operations, safety checks and recovery'**
  String get theatreHint;

  /// No description provided for @myWork.
  ///
  /// In en, this message translates to:
  /// **'My work'**
  String get myWork;

  /// No description provided for @myWorkHint.
  ///
  /// In en, this message translates to:
  /// **'Clock in, shifts, leave and training'**
  String get myWorkHint;

  /// No description provided for @sectionYou.
  ///
  /// In en, this message translates to:
  /// **'For you'**
  String get sectionYou;
}

class _AppLocalizationsDelegate extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  Future<AppLocalizations> load(Locale locale) {
    return SynchronousFuture<AppLocalizations>(lookupAppLocalizations(locale));
  }

  @override
  bool isSupported(Locale locale) => <String>['en', 'ha', 'ig', 'yo'].contains(locale.languageCode);

  @override
  bool shouldReload(_AppLocalizationsDelegate old) => false;
}

AppLocalizations lookupAppLocalizations(Locale locale) {


  // Lookup logic when only language code is specified.
  switch (locale.languageCode) {
    case 'en': return AppLocalizationsEn();
    case 'ha': return AppLocalizationsHa();
    case 'ig': return AppLocalizationsIg();
    case 'yo': return AppLocalizationsYo();
  }

  throw FlutterError(
    'AppLocalizations.delegate failed to load unsupported locale "$locale". This is likely '
    'an issue with the localizations generation tool. Please file an issue '
    'on GitHub with a reproducible sample app and the gen-l10n configuration '
    'that was used.'
  );
}
