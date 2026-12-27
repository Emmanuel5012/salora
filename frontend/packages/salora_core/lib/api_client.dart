import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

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

  Future<Map<String, dynamic>> delete(String path, {Object? body}) => _send('DELETE', path, body: body);

  /// A file as it is kept on the server, such as a picture. Files are larger than answers, so it may take longer.
  Future<Uint8List> file(String path) async {
    final response = await _exchange(http.Request('GET', Uri.parse('$baseUrl/$path')), limit: _fileTime);
    _read(response, file: true);
    return response.bodyBytes;
  }

  /// Sends one file, as a form does.
  Future<Map<String, dynamic>> upload(String path, {required String name, required Uint8List bytes}) async =>
      _read(await _exchange(http.MultipartRequest('POST', Uri.parse('$baseUrl/$path'))..files.add(http.MultipartFile.fromBytes('file', bytes, filename: name)), limit: _fileTime));

  Duration get _fileTime => timeout * 9;

  Future<Map<String, dynamic>> _send(String method, String path, {Object? body, Map<String, String>? query, Map<String, String>? extraHeaders}) async {
    final request = http.Request(method, Uri.parse('$baseUrl/$path').replace(queryParameters: (query == null || query.isEmpty) ? null : query));
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }
    return _read(await _exchange(request, extraHeaders: extraHeaders));
  }

  Future<http.Response> _exchange(http.BaseRequest request, {Map<String, String>? extraHeaders, Duration? limit}) async {
    request.headers.addAll({
      'Accept': 'application/json',
      if (token != null) 'Authorization': 'Bearer $token',
      if (organizationId != null) 'X-Organization': organizationId!,
      ...?extraHeaders,
    });
    try {
      final time = limit ?? timeout;
      return await http.Response.fromStream(await _http.send(request).timeout(time)).timeout(time);
    } on TimeoutException {
      throw ApiException(status: 0, code: 'network', message: 'The server took too long to answer. Check your connection and try again.');
    } on http.ClientException {
      throw ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.');
    } catch (_) {
      throw ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.');
    }
  }

  /// The answer, or the error the server described. A [file] that arrived is left as it is.
  Map<String, dynamic> _read(http.Response response, {bool file = false}) {
    if (file && response.statusCode == 200) return const {};
    Map<String, dynamic> decoded = const {};
    if (response.bodyBytes.isNotEmpty) {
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
