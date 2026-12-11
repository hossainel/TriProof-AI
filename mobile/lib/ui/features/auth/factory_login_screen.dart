import 'package:flutter/material.dart';
import 'package:triproof_ai_scanner/core/constants/app_theme.dart';
import 'package:triproof_ai_scanner/domain/enums/app_language.dart';
import 'package:triproof_ai_scanner/ui/view_models/app_view_model.dart';

/// Mandatory factory-worker gate shown before any factory scan is possible.
class FactoryLoginScreen extends StatefulWidget {
  /// Creates a [FactoryLoginScreen].
  const FactoryLoginScreen({
    super.key,
    required this.viewModel,
  });

  /// Central view model.
  final AppViewModel viewModel;

  @override
  State<FactoryLoginScreen> createState() => _FactoryLoginScreenState();
}

class _FactoryLoginScreenState extends State<FactoryLoginScreen> {
  late final TextEditingController _serverController;
  final TextEditingController _emailController = TextEditingController();
  final TextEditingController _passwordController = TextEditingController();
  bool _obscurePassword = true;

  @override
  void initState() {
    super.initState();
    _serverController = TextEditingController(
      text: widget.viewModel.serverBaseUrl,
    );
  }

  @override
  void dispose() {
    _serverController.dispose();
    _emailController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    FocusScope.of(context).unfocus();
    final server = _serverController.text.trim();
    if (server.isNotEmpty) {
      await widget.viewModel.setServerBaseUrl(server);
    }
    await widget.viewModel.loginFactory(
      email: _emailController.text.trim(),
      password: _passwordController.text,
    );
  }

  @override
  Widget build(BuildContext context) {
    final isBn = widget.viewModel.language == AppLanguage.bangla;
    return ListenableBuilder(
      listenable: widget.viewModel,
      builder: (context, _) {
        final busy = widget.viewModel.authBusy;
        return Scaffold(
          backgroundColor: AppTheme.brandNavy,
          body: SafeArea(
            child: Center(
              child: SingleChildScrollView(
                padding: const EdgeInsets.all(22),
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 440),
                  child: Card(
                    key: const Key('factory_login_screen'),
                    margin: EdgeInsets.zero,
                    child: Padding(
                      padding: const EdgeInsets.fromLTRB(22, 24, 22, 22),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          const Icon(
                            Icons.factory_outlined,
                            size: 42,
                            color: AppTheme.brandNavy,
                          ),
                          const SizedBox(height: 10),
                          Text(
                            isBn ? 'TriProof Factory লগইন' : 'TriProof Factory Login',
                            textAlign: TextAlign.center,
                            style: const TextStyle(
                              fontSize: 22,
                              fontWeight: FontWeight.w900,
                              color: AppTheme.brandNavy,
                            ),
                          ),
                          const SizedBox(height: 6),
                          Text(
                            isBn
                                ? 'স্ক্যান করার আগে কারখানার কর্মী/অ্যাডমিন অ্যাকাউন্ট দিয়ে লগইন করুন।'
                                : 'Sign in with a factory worker, factory admin or administrator account before scanning.',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              fontSize: 12.5,
                              color: Colors.grey.shade700,
                            ),
                          ),
                          const SizedBox(height: 18),
                          TextField(
                            key: const Key('factory_server_url_field'),
                            controller: _serverController,
                            keyboardType: TextInputType.url,
                            decoration: const InputDecoration(
                              labelText: 'TriProof website URL',
                              prefixIcon: Icon(Icons.public_rounded),
                            ),
                          ),
                          const SizedBox(height: 10),
                          TextField(
                            key: const Key('factory_email_field'),
                            controller: _emailController,
                            keyboardType: TextInputType.emailAddress,
                            autofillHints: const [AutofillHints.username],
                            decoration: const InputDecoration(
                              labelText: 'Factory email',
                              prefixIcon: Icon(Icons.mail_outline_rounded),
                            ),
                          ),
                          const SizedBox(height: 10),
                          TextField(
                            key: const Key('factory_password_field'),
                            controller: _passwordController,
                            obscureText: _obscurePassword,
                            autofillHints: const [AutofillHints.password],
                            onSubmitted: (_) => busy ? null : _submit(),
                            decoration: InputDecoration(
                              labelText: 'Password',
                              prefixIcon: const Icon(Icons.lock_outline_rounded),
                              suffixIcon: IconButton(
                                onPressed: () => setState(
                                  () => _obscurePassword = !_obscurePassword,
                                ),
                                icon: Icon(
                                  _obscurePassword
                                      ? Icons.visibility_outlined
                                      : Icons.visibility_off_outlined,
                                ),
                              ),
                            ),
                          ),
                          if (widget.viewModel.authError != null) ...[
                            const SizedBox(height: 12),
                            Container(
                              padding: const EdgeInsets.all(10),
                              decoration: BoxDecoration(
                                color: const Color(0xFFFEF2F2),
                                borderRadius: BorderRadius.circular(10),
                                border: Border.all(
                                  color: const Color(0xFFFECACA),
                                ),
                              ),
                              child: Text(
                                widget.viewModel.authError!,
                                style: const TextStyle(
                                  color: Color(0xFFB91C1C),
                                  fontSize: 12,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                            ),
                          ],
                          const SizedBox(height: 16),
                          SizedBox(
                            height: 48,
                            child: FilledButton.icon(
                              key: const Key('factory_login_button'),
                              onPressed: busy ? null : _submit,
                              icon: busy
                                  ? const SizedBox(
                                      width: 18,
                                      height: 18,
                                      child: CircularProgressIndicator(
                                        strokeWidth: 2,
                                        color: Colors.white,
                                      ),
                                    )
                                  : const Icon(Icons.login_rounded),
                              label: Text(
                                busy
                                    ? (isBn ? 'লগইন হচ্ছে...' : 'Signing in...')
                                    : (isBn ? 'লগইন করুন' : 'Sign in to factory'),
                                style: const TextStyle(
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                          ),
                          const SizedBox(height: 10),
                          Text(
                            isBn
                                ? 'ফ্যাক্টরি স্ক্যান কখনও গ্রাহকের মালিকানা দাবি বা পরিবর্তন করে না।'
                                : 'Factory scans never claim or change customer ownership.',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              fontSize: 11,
                              color: Colors.grey.shade600,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
        );
      },
    );
  }
}
