/// Choosing a file from this computer, and giving one to it. Only the app in a browser can do either; on a phone [canUseFiles] is false.
library;

export 'files_none.dart' if (dart.library.html) 'files_web.dart';
