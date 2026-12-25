import 'package:flutter/material.dart';

import 'api_client.dart';

/// A message a person can act on, never a stack trace or a raw server dump.
String friendlyError(Object error) {
  if (error is ApiException) {
    if (error.isNetwork) return error.message;
    final field = error.firstFieldError;
    if (error.code == 'validation_failed' && field != null) return field;
    return error.message;
  }
  return 'Something went wrong. Please try again.';
}

class ErrorBanner extends StatelessWidget {
  const ErrorBanner(this.message, {super.key});

  final String message;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      liveRegion: true,
      child: Container(
        width: double.infinity,
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(color: scheme.errorContainer, borderRadius: BorderRadius.circular(8)),
        child: Text(message, style: TextStyle(color: scheme.onErrorContainer)),
      ),
    );
  }
}
