import 'package:triproof_ai_scanner/app_bootstrap.dart';
import 'package:triproof_ai_scanner/domain/enums/app_mode.dart';

/// Factory operations entrypoint (mandatory worker login, non-ownership scans).
Future<void> main() => bootstrap(AppMode.factory);
