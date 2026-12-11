import 'package:triproof_ai_scanner/app_bootstrap.dart';
import 'package:triproof_ai_scanner/domain/enums/app_mode.dart';

/// Customer verification entrypoint (guest-first, optional registered account).
Future<void> main() => bootstrap(AppMode.customer);
