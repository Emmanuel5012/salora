import 'app_localizations.dart';

/// The translations for Igbo (`ig`).
class AppLocalizationsIg extends AppLocalizations {
  AppLocalizationsIg([String locale = 'ig']) : super(locale);

  @override
  String get appTitle => 'Salora Ndị Ọrụ';

  @override
  String homeHello(String name) {
    return 'Nnọọ, $name';
  }

  @override
  String get patients => 'Ndị ọrịa';

  @override
  String get patientsHint => 'Chọọ site n\'aha, nọmba MRN ma ọ bụ nọmba ekwentị';

  @override
  String get appointments => 'Oge nzute';

  @override
  String get queues => 'Ahịrị';

  @override
  String get billing => 'Ego na ndekọ ego';

  @override
  String get billingHint => 'Akwụkwọ ego na ịkwụ ụgwọ';

  @override
  String get pharmacy => 'Ụlọ ọgwụ ahịa ọgwụ';

  @override
  String get pharmacyHint => 'Lelee ma nye ọgwụ edepụtara';

  @override
  String get phones => 'Ekwentị';

  @override
  String get phonesHint => 'Kwenye ma ọ bụ wepụ ekwentị a na-eji na-enweghị ịntanetị';

  @override
  String get referrals => 'Izipu gaa ụlọ ọgwụ ọzọ';

  @override
  String get referralsHint => 'Akwụkwọ ozi e zigara na ndị e natara site n\'ụlọ ọgwụ ndị ọzọ';

  @override
  String get counterSales => 'Ire ahịa n\'elu tebụl';

  @override
  String get counterSalesHint => 'Ire ọgwụ n\'elu tebụl na rịsịtị';

  @override
  String get insurance => 'Mkpuchi (insurance)';

  @override
  String get insuranceHint => 'Nkwuputa na nkwado tupu ọgwụgwọ';

  @override
  String get signOut => 'Pụọ';

  @override
  String get switchOrganization => 'Gbanwee òtù';

  @override
  String get noScreens => 'Ọrụ gị enweghị ihuenyo ọ bụla na ngwa a ugbu a. A na-agbakwunye ọzọ.';

  @override
  String get useBiometric => 'Jiri mkpịsị aka ma ọ bụ ihu';
}
