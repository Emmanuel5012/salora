import 'package:flutter/widgets.dart';

import 'app_localizations.dart';

/// The app's words in the person's language, falling back to English where the screen was built without the localisation delegates (as in tests).
AppLocalizations tr(BuildContext context) => Localizations.of<AppLocalizations>(context, AppLocalizations) ?? lookupAppLocalizations(const Locale('en'));
