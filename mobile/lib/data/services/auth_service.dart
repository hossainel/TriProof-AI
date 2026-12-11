import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:triproof_ai_scanner/data/services/secure_keystore_service.dart';
import 'package:triproof_ai_scanner/data/services/trust_sync_service.dart';

/// Authenticated session for either a factory worker or a registered customer.
class AuthSession {
  /// Creates an [AuthSession].
  const AuthSession({
    required this.token,
    required this.userId,
    required this.name,
    required this.email,
    required this.role,
    this.phone,
  });

  /// Bearer token used for scan uploads and account history.
  final String token;

  /// Backend user id.
  final int userId;

  /// Display name.
  final String name;

  /// Email address (generated for phone-only customer accounts).
  final String email;

  /// Phone number when supplied.
  final String? phone;

  /// Backend role (`factory_worker`, `factory_admin`, `admin`, `customer`).
  final String role;

  /// Whether the token belongs to a factory-side account.
  bool get isFactoryRole => const {
        'factory_qa',
        'factory_worker',
        'factory_admin',
        'admin',
      }.contains(role);

  /// Whether the token belongs to a registered customer.
  bool get isCustomer => role == 'customer';

  /// Serializes the session for secure storage.
  String toJson() => jsonEncode({
        'token': token,
        'user_id': userId,
        'name': name,
        'email': email,
        'phone': phone,
        'role': role,
      });

  /// Restores a session from secure storage.
  factory AuthSession.fromJson(Map<String, dynamic> json) => AuthSession(
        token: (json['token'] as String?) ?? '',
        userId: (json['user_id'] as num?)?.toInt() ?? 0,
        name: (json['name'] as String?) ?? '',
        email: (json['email'] as String?) ?? '',
        phone: json['phone'] as String?,
        role: (json['role'] as String?) ?? '',
      );
}

/// Login/registration client for the factory and optional customer accounts.
///
/// Tokens are stored in Android Keystore / iOS Keychain through the existing
/// [SecureKeystoreService] secure store. No credential is persisted.
class AuthService {
  /// Creates an [AuthService].
  AuthService({
    required SecureKeystoreService keystoreService,
    http.Client? httpClient,
  })  : _keystore = keystoreService,
        _http = httpClient ?? http.Client();

  static const String _sessionKey = 'TRIPROOF_AUTH_SESSION';

  final SecureKeystoreService _keystore;
  final http.Client _http;

  /// Restores the persisted session, if any.
  Future<AuthSession?> restore() async {
    final raw = await _keystore.read(_sessionKey);
    if (raw == null || raw.trim().isEmpty) return null;
    try {
      final decoded = jsonDecode(raw);
      if (decoded is! Map<String, dynamic>) return null;
      final session = AuthSession.fromJson(decoded);
      return session.token.isEmpty ? null : session;
    } catch (_) {
      return null;
    }
  }

  /// Signs a factory worker into `/api/v1/auth/login`.
  Future<AuthSession> loginFactory({
    required String baseUrl,
    required String email,
    required String password,
  }) async {
    final session = await _login(
      baseUrl: baseUrl,
      path: '/api/v1/auth/login',
      body: {'email': email.trim(), 'password': password},
    );

    if (!session.isFactoryRole) {
      await logout();
      throw const AuthException(
        'This account is not a factory worker, factory admin or administrator.',
      );
    }

    return session;
  }

  /// Signs a registered customer into `/api/v1/auth/customer/login`.
  Future<AuthSession> loginCustomer({
    required String baseUrl,
    required String identifier,
    required String password,
  }) async {
    final session = await _login(
      baseUrl: baseUrl,
      path: '/api/v1/auth/customer/login',
      body: {'login': identifier.trim(), 'password': password},
    );

    if (!session.isCustomer) {
      await logout();
      throw const AuthException('This account is not a customer account.');
    }

    return session;
  }

  /// Creates a customer account via `/api/v1/auth/customer/register`.
  Future<AuthSession> registerCustomer({
    required String baseUrl,
    required String name,
    required String email,
    required String password,
    String? phone,
  }) async {
    final session = await _login(
      baseUrl: baseUrl,
      path: '/api/v1/auth/customer/register',
      body: {
        'name': name.trim(),
        'email': email.trim(),
        if (phone != null && phone.trim().isNotEmpty) 'phone': phone.trim(),
        'password': password,
        'password_confirmation': password,
      },
    );

    if (!session.isCustomer) {
      await logout();
      throw const AuthException('Registration did not return a customer account.');
    }

    return session;
  }

  /// Fetches the registered customer's verified ownership history.
  Future<List<Map<String, dynamic>>> fetchOwnedProducts({
    required String baseUrl,
    required AuthSession session,
  }) async {
    final origin = TrustSyncService.normalizeBaseUrl(baseUrl);
    final response = await _http.get(
      Uri.parse('$origin/api/v1/auth/customer/scans'),
      headers: {
        HttpHeaders.acceptHeader: 'application/json',
        HttpHeaders.authorizationHeader: 'Bearer ${session.token}',
      },
    ).timeout(const Duration(seconds: 10));

    if (response.statusCode < 200 || response.statusCode >= 300) {
      throw AuthException('Could not load ownership history (${response.statusCode}).');
    }

    final body = jsonDecode(response.body) as Map<String, dynamic>;
    final data = body['data'] as Map<String, dynamic>? ?? const {};
    final products = data['owned_products'] as List<dynamic>? ?? const [];
    return products.whereType<Map<String, dynamic>>().toList();
  }

  /// Removes the persisted session and cached base URL.
  Future<void> logout() async {
    await _keystore.delete(_sessionKey);
  }

  Future<AuthSession> _login({
    required String baseUrl,
    required String path,
    required Map<String, Object?> body,
  }) async {
    final origin = TrustSyncService.normalizeBaseUrl(baseUrl);
    final response = await _http
        .post(
          Uri.parse('$origin$path'),
          headers: {
            HttpHeaders.acceptHeader: 'application/json',
            HttpHeaders.contentTypeHeader: 'application/json; charset=UTF-8',
          },
          body: jsonEncode(body),
        )
        .timeout(const Duration(seconds: 12));

    final Map<String, dynamic> decoded;
    try {
      decoded = jsonDecode(response.body) as Map<String, dynamic>;
    } catch (_) {
      throw AuthException('The server returned an unreadable response (${response.statusCode}).');
    }

    if (response.statusCode < 200 || response.statusCode >= 300) {
      final error = decoded['error'];
      if (error is Map && error['message'] is String) {
        throw AuthException(error['message'] as String);
      }
      throw AuthException('Sign-in failed (${response.statusCode}).');
    }

    final data = decoded['data'] as Map<String, dynamic>? ?? const {};
    final user = data['user'] as Map<String, dynamic>? ?? const {};
    final token = (data['token'] as String?) ?? '';
    if (token.isEmpty) {
      throw const AuthException('The server did not return an access token.');
    }

    final session = AuthSession(
      token: token,
      userId: (user['id'] as num?)?.toInt() ?? 0,
      name: (user['name'] as String?) ?? '',
      email: (user['email'] as String?) ?? '',
      phone: user['phone'] as String?,
      role: (user['role'] as String?) ?? '',
    );

    await _keystore.write(_sessionKey, session.toJson());
    return session;
  }
}

/// User-facing authentication failure with a safe message.
class AuthException implements Exception {
  /// Creates an [AuthException].
  const AuthException(this.message);

  /// Human-readable failure detail.
  final String message;

  @override
  String toString() => message;
}
