import 'package:flutter/material.dart';
import 'package:triproof_ai_scanner/data/repositories/sync_repository.dart';
import 'package:triproof_ai_scanner/data/repositories/verification_repository.dart';
import 'package:triproof_ai_scanner/data/services/api_client.dart';
import 'package:triproof_ai_scanner/data/services/crypto_service.dart';
import 'package:triproof_ai_scanner/data/services/database_helper.dart';
import 'package:triproof_ai_scanner/data/services/feedback_service.dart';
import 'package:triproof_ai_scanner/data/services/location_time_service.dart';
import 'package:triproof_ai_scanner/data/services/notification_service.dart';
import 'package:triproof_ai_scanner/data/services/secure_keystore_service.dart';
import 'package:triproof_ai_scanner/domain/enums/app_mode.dart';
import 'package:triproof_ai_scanner/ui/app.dart';
import 'package:triproof_ai_scanner/ui/view_models/app_view_model.dart';

/// Shared bootstrap for the factory and customer products.
Future<void> bootstrap(AppMode mode) async {
  WidgetsFlutterBinding.ensureInitialized();

  final keystoreService = SecureKeystoreService();
  final databaseHelper = DatabaseHelper(keystoreService: keystoreService);
  final cryptoService = CryptoService(
    keystoreService: keystoreService,
    databaseHelper: databaseHelper,
  );
  final feedbackService = DeviceFeedbackService();
  final locationTimeService = GeolocatorTimeService(
    keystoreService: keystoreService,
  );
  final notificationService = LocalPushNotificationService();
  final apiClient = HttpCloudApiClient();

  final verificationRepository = VerificationRepository(
    keystoreService: keystoreService,
    cryptoService: cryptoService,
    databaseHelper: databaseHelper,
    feedbackService: feedbackService,
    locationTimeService: locationTimeService,
  );

  final syncRepository = SyncRepository(
    keystoreService: keystoreService,
    databaseHelper: databaseHelper,
    apiClient: apiClient,
    notificationService: notificationService,
    feedbackService: feedbackService,
  );

  final viewModel = AppViewModel(
    keystoreService: keystoreService,
    cryptoService: cryptoService,
    databaseHelper: databaseHelper,
    verificationRepository: verificationRepository,
    syncRepository: syncRepository,
    notificationService: notificationService,
    locationTimeService: locationTimeService,
    appMode: mode,
  );

  await viewModel.initialize();

  runApp(
    TriProofApp(
      viewModel: viewModel,
      feedbackService: feedbackService,
    ),
  );
}
