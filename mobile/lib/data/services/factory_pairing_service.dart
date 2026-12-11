import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:triproof_ai_scanner/data/services/auth_service.dart';
import 'package:triproof_ai_scanner/data/services/trust_sync_service.dart';

/// Result of a Scope 1 factory outer/inner label pairing check.
class PairingResult {
  /// Creates a [PairingResult].
  const PairingResult({
    required this.matched,
    required this.message,
    this.outerSerial,
    this.innerSerial,
    this.factoryId,
    this.machineId,
    this.batchId,
    this.unitNumber,
    this.stationId,
    this.pairedAt,
  });

  /// Whether the inner signature is the exact valid signature for the outer.
  final bool matched;

  /// Backend confirmation or mismatch text.
  final String message;

  /// Scanned outer serial.
  final String? outerSerial;

  /// Scanned inner Base64 signature.
  final String? innerSerial;

  /// Factory id parsed from the serial.
  final String? factoryId;

  /// Machine id parsed from the serial.
  final String? machineId;

  /// Batch id parsed from the serial.
  final String? batchId;

  /// Unit number parsed from the serial.
  final String? unitNumber;

  /// Station id recorded for the event.
  final String? stationId;

  /// Pairing timestamp.
  final DateTime? pairedAt;
}

/// Client for `POST /api/v1/factory/pair-labels`.
class FactoryPairingService {
  /// Creates a [FactoryPairingService].
  FactoryPairingService({http.Client? httpClient})
      : _http = httpClient ?? http.Client();

  final http.Client _http;

  /// Verifies an outer/inner pair without affecting customer ownership.
  Future<PairingResult> pair({
    required String baseUrl,
    required AuthSession session,
    required String outerSerial,
    required String innerSerial,
    required String stationId,
  }) async {
    final origin = TrustSyncService.normalizeBaseUrl(baseUrl);
    final response = await _http
        .post(
          Uri.parse('$origin/api/v1/factory/pair-labels'),
          headers: {
            HttpHeaders.acceptHeader: 'application/json',
            HttpHeaders.contentTypeHeader: 'application/json; charset=UTF-8',
            HttpHeaders.authorizationHeader: 'Bearer ${session.token}',
          },
          body: jsonEncode({
            'outer_serial': outerSerial.trim(),
            'inner_serial': innerSerial.trim(),
            'station_id': stationId,
          }),
        )
        .timeout(const Duration(seconds: 15));

    final Map<String, dynamic> body;
    try {
      body = jsonDecode(response.body) as Map<String, dynamic>;
    } catch (_) {
      throw const AuthException('The server returned an unreadable pairing response.');
    }

    final data = body['data'] as Map<String, dynamic>? ?? const {};
    if (response.statusCode >= 200 && response.statusCode < 300) {
      return PairingResult(
        matched: data['matched'] == true,
        message: (data['message'] as String?) ?? 'PAIRING VERIFIED — MATCHED',
        outerSerial: data['outer_serial'] as String?,
        innerSerial: data['inner_serial'] as String?,
        factoryId: data['factory_id'] as String?,
        machineId: data['machine_id'] as String?,
        batchId: data['batch_id'] as String?,
        unitNumber: data['unit_number'] as String?,
        stationId: data['station_id'] as String?,
        pairedAt: DateTime.tryParse((data['paired_at'] as String?) ?? ''),
      );
    }

    final error = body['error'];
    final message = error is Map && error['message'] is String
        ? error['message'] as String
        : 'Pairing check failed (${response.statusCode}).';
    throw AuthException(message);
  }
}
