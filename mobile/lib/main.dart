import 'package:triproof_ai_scanner/app_bootstrap.dart';
import 'package:triproof_ai_scanner/domain/enums/app_mode.dart';

export 'ui/app.dart';

/// Default entrypoint: customer verification app (guest-first, optional login).
Future<void> main() => bootstrap(AppMode.customer);
