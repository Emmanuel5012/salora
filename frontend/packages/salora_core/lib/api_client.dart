import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

/// An error answered by the server (using its `{error:{code,message,details}}` envelope) or a failure to reach it.
class ApiException implements Exception {
  ApiException({required this.status, required this.code, required this.message, this.details});

  final int status;
  final String code;
  final String message;
  final Map<String, dynamic>? details;

  bool get isNetwork => status == 0;
  bool get isUnauthorized => status == 401;
  bool get isForbidden => status == 403;
  bool get isNotFound => status == 404;

  /// The first field-level message of a validation error, if any.
  String? get firstFieldError {
    final d = details;
    if (d == null) return null;
    for (final v in d.values) {
      if (v is List && v.isNotEmpty) return v.first.toString();
      if (v is String) return v;
    }
    return null;
  }

  @override
  String toString() => 'ApiException($status $code: $message)';
}

/// Thin JSON client for the Salora API. It carries the bearer token and the selected organization on every call, maps errors to
/// [ApiException], and tells the owner when the token is no longer accepted.
class ApiClient {
  ApiClient({required this.baseUrl, http.Client? httpClient, this.timeout = const Duration(seconds: 20)}) : _http = httpClient ?? http.Client();

  final String baseUrl;
  final Duration timeout;
  final http.Client _http;

  String? token;
  String? organizationId;

  /// Called when the server answers 401 to an authenticated request (token expired or revoked).
  void Function()? onUnauthorized;

  Future<Map<String, dynamic>> get(String path, {Map<String, String>? query}) => _send('GET', path, query: query);

  Future<Map<String, dynamic>> post(String path, {Object? body, Map<String, String>? headers}) => _send('POST', path, body: body, extraHeaders: headers);

  Future<Map<String, dynamic>> patch(String path, {Object? body}) => _send('PATCH', path, body: body);

  Future<Map<String, dynamic>> put(String path, {Object? body}) => _send('PUT', path, body: body);

  Future<Map<String, dynamic>> delete(String path) => _send('DELETE', path);

  Future<Map<String, dynamic>> _send(String method, String path, {Object? body, Map<String, String>? query, Map<String, String>? extraHeaders}) async {
    final uri = Uri.parse('$baseUrl/$path').replace(queryParameters: (query == null || query.isEmpty) ? null : query);
    final headers = <String, String>{
      'Accept': 'application/json',
      if (body != null) 'Content-Type': 'application/json',
      if (token != null) 'Authorization': 'Bearer $token',
      if (organizationId != null) 'X-Organization': organizationId!,
      ...?extraHeaders,
    };

    http.Response response;
    try {
      final request = http.Request(method, uri)..headers.addAll(headers);
      if (body != null) request.body = jsonEncode(body);
      response = await http.Response.fromStream(await _http.send(request).timeout(timeout));
    } on TimeoutException {
      throw ApiException(status: 0, code: 'network', message: 'The server took too long to answer. Check your connection and try again.');
    } on http.ClientException {
      throw ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.');
    } catch (_) {
      throw ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.');
    }

    Map<String, dynamic> decoded = const {};
    if (response.body.isNotEmpty) {
      try {
        final raw = jsonDecode(utf8.decode(response.bodyBytes));
        if (raw is Map<String, dynamic>) decoded = raw;
      } catch (_) {
        // not JSON (for example a proxy error page): handled below
      }
    }

    if (response.statusCode >= 200 && response.statusCode < 300) return decoded;

    final error = decoded['error'];
    final exception = ApiException(
      status: response.statusCode,
      code: error is Map && error['code'] is String ? error['code'] as String : 'http_${response.statusCode}',
      message: error is Map && error['message'] is String ? error['message'] as String : 'The server could not complete the request (${response.statusCode}).',
      details: error is Map && error['details'] is Map ? Map<String, dynamic>.from(error['details'] as Map) : null,
    );
    if (exception.isUnauthorized && token != null) onUnauthorized?.call();
    throw exception;
  }

  void close() => _http.close();
}
