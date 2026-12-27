import 'app_localizations.dart';

/// The translations for Hausa (`ha`).
class AppLocalizationsHa extends AppLocalizations {
  AppLocalizationsHa([String locale = 'ha']) : super(locale);

  @override
  String get appTitle => 'Salora Ma\'aikata';

  @override
  String homeHello(String name) {
    return 'Sannu, $name';
  }

  @override
  String get patients => 'Marasa lafiya';

  @override
  String get patientsHint => 'Nemi da suna, lambar MRN ko lambar waya';

  @override
  String get appointments => 'Alƙawura';

  @override
  String get queues => 'Layuka';

  @override
  String get billing => 'Kuɗi da lissafi';

  @override
  String get billingHint => 'Takardun kuɗi da biyan kuɗi';

  @override
  String get pharmacy => 'Kantin magani';

  @override
  String get pharmacyHint => 'Duba da bayar da magungunan da aka rubuta';

  @override
  String get phones => 'Wayoyi';

  @override
  String get phonesHint => 'Amince ko cire wayoyin da ake amfani da su ba tare da intanet ba';

  @override
  String get referrals => 'Aikawa zuwa wani asibiti';

  @override
  String get referralsHint => 'Wasiƙun da aka aika da waɗanda aka karɓa daga wasu asibitoci';

  @override
  String get counterSales => 'Sayarwa a kanti';

  @override
  String get counterSalesHint => 'Sayar da magani a kanti da rasit';

  @override
  String get insurance => 'Inshora';

  @override
  String get insuranceHint => 'Da\'awa da amincewa kafin magani';

  @override
  String get signOut => 'Fita';

  @override
  String get switchOrganization => 'Canza ƙungiya';

  @override
  String get noScreens => 'Matsayinka bai da wani allo a wannan manhaja tukuna. Ana ƙarawa.';

  @override
  String get useBiometric => 'Yi amfani da yatsa ko fuska';

  @override
  String get appointmentsHint => 'Yi alƙawari, tabbatar da karɓar mara lafiya';

  @override
  String get queuesHint => 'Wa ke jira, wa aka kira, wa ake dubawa';

  @override
  String get sectionCare => 'Marasa lafiya da kulawa';

  @override
  String get sectionMoney => 'Biyan kuɗi';

  @override
  String get sectionHospital => 'Tafiyar da asibiti';

  @override
  String get sectionPhones => 'Wayoyi da aiki ba intanet';

  @override
  String get home => 'Shafin farko';

  @override
  String get criticalResults => 'Sakamako mai haɗari (critical)';

  @override
  String get criticalResultsHint => 'Sakamakon da ke buƙatar mataki yanzu';

  @override
  String get laboratory => 'Dakin gwaje-gwaje';

  @override
  String get laboratoryHint => 'Samfura, sakamako da tantancewa';

  @override
  String get emergency => 'Gaggawa (emergency)';

  @override
  String get emergencyHint => 'Waɗanda suka iso, tantancewa da magani';

  @override
  String get radiology => 'Sashen hoto (radiology)';

  @override
  String get radiologyHint => 'X-ray, hotunan jiki da rahotanni';

  @override
  String get wards => 'Dakunan kwanciya (wards)';

  @override
  String get wardsHint => 'Gadaje, magunguna, zagaye da miƙa aiki';

  @override
  String get inventory => 'Kayan ajiya (inventory)';

  @override
  String get inventoryHint => 'Kaya, oda da masu kawo kaya';

  @override
  String get staff => 'Ma\'aikata';

  @override
  String get staffHint => 'Waɗanda suke nan, jadawalin aiki, hutu da horo';

  @override
  String get reports => 'Rahotanni';

  @override
  String get reportsHint => 'Ayyuka, jinya, kuɗi da littattafan lissafi';

  @override
  String get theatre => 'Ɗakin tiyata';

  @override
  String get theatreHint => 'Tiyata, binciken tsaro da farfaɗowa';

  @override
  String get myWork => 'Aikina';

  @override
  String get myWorkHint => 'Shiga aiki, lokutan aiki, hutu da horo';

  @override
  String get sectionYou => 'Naka';
}
