import 'package:flutter/material.dart';
import 'package:triproof_ai_scanner/core/constants/app_theme.dart';
import 'package:triproof_ai_scanner/domain/enums/app_language.dart';
import 'package:triproof_ai_scanner/ui/view_models/app_view_model.dart';

/// Shows the optional customer account / factory profile sheet.
Future<void> showAccountSheet(
  BuildContext context,
  AppViewModel viewModel,
) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => CustomerAccountSheet(viewModel: viewModel),
  );
}

/// Guest-first customer banner plus optional login/registration/profile.
class CustomerAccountSheet extends StatefulWidget {
  /// Creates a [CustomerAccountSheet].
  const CustomerAccountSheet({
    super.key,
    required this.viewModel,
  });

  /// Central view model.
  final AppViewModel viewModel;

  @override
  State<CustomerAccountSheet> createState() => _CustomerAccountSheetState();
}

class _CustomerAccountSheetState extends State<CustomerAccountSheet> {
  final TextEditingController _nameController = TextEditingController();
  final TextEditingController _emailController = TextEditingController();
  final TextEditingController _phoneController = TextEditingController();
  final TextEditingController _passwordController = TextEditingController();
  bool _registerMode = false;
  bool _obscurePassword = true;

  @override
  void initState() {
    super.initState();
    if (widget.viewModel.isCustomerAuthenticated) {
      widget.viewModel.refreshOwnedProducts();
    }
  }

  @override
  void dispose() {
    _nameController.dispose();
    _emailController.dispose();
    _phoneController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _login() async {
    await widget.viewModel.loginCustomer(
      identifier: _emailController.text.trim(),
      password: _passwordController.text,
    );
    if (!mounted) return;
    if (widget.viewModel.isCustomerAuthenticated) {
      setState(() {});
    }
  }

  Future<void> _register() async {
    await widget.viewModel.registerCustomer(
      name: _nameController.text.trim(),
      email: _emailController.text.trim(),
      password: _passwordController.text,
      phone: _phoneController.text.trim(),
    );
    if (!mounted) return;
    if (widget.viewModel.isCustomerAuthenticated) {
      setState(() {});
      await widget.viewModel.refreshOwnedProducts();
    }
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: widget.viewModel,
      builder: (context, _) {
        final isBn = widget.viewModel.language == AppLanguage.bangla;
        final session = widget.viewModel.authSession;
        final signedIn = session != null;

        return SafeArea(
          child: Padding(
            padding: EdgeInsets.only(
              left: 18,
              right: 18,
              top: 16,
              bottom: 18 + MediaQuery.of(context).viewInsets.bottom,
            ),
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      CircleAvatar(
                        backgroundColor: AppTheme.brandNavy.withValues(alpha: 0.1),
                        child: Icon(
                          signedIn
                              ? Icons.verified_user_rounded
                              : Icons.person_outline_rounded,
                          color: AppTheme.brandNavy,
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              signedIn
                                  ? session.name
                                  : (isBn
                                        ? 'অতিথি যাচাইকরণ'
                                        : 'Guest verification'),
                              style: const TextStyle(
                                fontSize: 17,
                                fontWeight: FontWeight.w900,
                                color: AppTheme.brandNavy,
                              ),
                            ),
                            Text(
                              signedIn
                                  ? '${session.role} · ${session.email}'
                                  : (isBn
                                        ? 'অ্যাকাউন্ট ছাড়াই স্ক্যান করুন'
                                        : 'Scan without an account'),
                              style: TextStyle(
                                fontSize: 11.5,
                                color: Colors.grey.shade700,
                              ),
                            ),
                          ],
                        ),
                      ),
                      IconButton(
                        onPressed: () => Navigator.of(context).pop(),
                        icon: const Icon(Icons.close_rounded),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  if (signedIn) ...[
                    if (widget.viewModel.isFactoryAuthenticated) ...[
                      _infoCard(
                        isBn
                            ? 'অপারেশনাল স্ক্যান — গ্রাহকের মালিকানা দাবি করে না'
                            : 'Operational Scan — Does Not Claim Customer Ownership',
                        Icons.shield_outlined,
                      ),
                      const SizedBox(height: 10),
                      OutlinedButton.icon(
                        key: const Key('account_logout_button'),
                        onPressed: () async {
                          await widget.viewModel.logout();
                          if (context.mounted) Navigator.of(context).pop();
                        },
                        icon: const Icon(Icons.logout_rounded),
                        label: Text(isBn ? 'লগআউট' : 'Sign out'),
                      ),
                    ] else ...[
                      Text(
                        isBn
                            ? 'আপনার নিবন্ধিত পণ্য'
                            : 'Your registered products',
                        style: const TextStyle(
                          fontWeight: FontWeight.w800,
                          fontSize: 13.5,
                        ),
                      ),
                      const SizedBox(height: 8),
                      if (widget.viewModel.ownedProducts.isEmpty)
                        _infoCard(
                          isBn
                              ? 'এখনও কোনো পণ্য নিবন্ধিত হয়নি।'
                              : 'No products registered yet.',
                          Icons.inventory_2_outlined,
                        )
                      else
                        ...widget.viewModel.ownedProducts.take(8).map((unit) {
                          return Card(
                            margin: const EdgeInsets.only(bottom: 6),
                            elevation: 0,
                            shape: RoundedRectangleBorder(
                              borderRadius: BorderRadius.circular(10),
                              side: BorderSide(color: Colors.grey.shade200),
                            ),
                            child: ListTile(
                              dense: true,
                              leading: const Icon(
                                Icons.inventory_2_outlined,
                                color: AppTheme.genuineGreen,
                              ),
                              title: Text(
                                '${unit['outer_serial']}',
                                style: const TextStyle(
                                  fontSize: 11.5,
                                  fontFamily: 'monospace',
                                ),
                              ),
                              subtitle: Text(
                                '${unit['batch_id']} · ${unit['status']}',
                                style: const TextStyle(fontSize: 10.5),
                              ),
                            ),
                          );
                        }),
                      const SizedBox(height: 6),
                      OutlinedButton.icon(
                        key: const Key('account_logout_button'),
                        onPressed: () async {
                          await widget.viewModel.logout();
                          if (context.mounted) Navigator.of(context).pop();
                        },
                        icon: const Icon(Icons.logout_rounded),
                        label: Text(isBn ? 'লগআউট' : 'Sign out'),
                      ),
                    ],
                  ] else ...[
                    _infoCard(
                      isBn
                          ? 'অতিথি হিসেবে স্ক্যান করা যাবে, কিন্তু ক্লোন সুরক্ষা ও মালিকানা ইতিহাসের জন্য নিবন্ধন করুন।'
                          : 'Guest scanning works instantly. Register to protect ownership and keep a verified product history.',
                      Icons.bolt_rounded,
                    ),
                    const SizedBox(height: 12),
                    if (_registerMode) ...[
                      TextField(
                        key: const Key('customer_register_name'),
                        controller: _nameController,
                        textInputAction: TextInputAction.next,
                        decoration: const InputDecoration(
                          labelText: 'Full name',
                          prefixIcon: Icon(Icons.person_outline),
                        ),
                      ),
                      const SizedBox(height: 8),
                    ],
                    TextField(
                      key: const Key('customer_identifier_field'),
                      controller: _emailController,
                      keyboardType: TextInputType.emailAddress,
                      textInputAction: TextInputAction.next,
                      decoration: InputDecoration(
                        labelText: _registerMode ? 'Email' : 'Email or phone',
                        prefixIcon: const Icon(Icons.alternate_email_rounded),
                      ),
                    ),
                    if (_registerMode) ...[
                      const SizedBox(height: 8),
                      TextField(
                        key: const Key('customer_phone_field'),
                        controller: _phoneController,
                        keyboardType: TextInputType.phone,
                        textInputAction: TextInputAction.next,
                        decoration: const InputDecoration(
                          labelText: 'Phone (optional)',
                          prefixIcon: Icon(Icons.phone_outlined),
                        ),
                      ),
                    ],
                    const SizedBox(height: 8),
                    TextField(
                      key: const Key('customer_password_field'),
                      controller: _passwordController,
                      obscureText: _obscurePassword,
                      onSubmitted: (_) =>
                          widget.viewModel.authBusy
                              ? null
                              : (_registerMode ? _register() : _login()),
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
                      const SizedBox(height: 10),
                      Text(
                        widget.viewModel.authError!,
                        style: const TextStyle(
                          color: Color(0xFFB91C1C),
                          fontSize: 12,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ],
                    const SizedBox(height: 12),
                    SizedBox(
                      height: 46,
                      child: FilledButton.icon(
                        key: Key(
                          _registerMode
                              ? 'customer_register_button'
                              : 'customer_login_button',
                        ),
                        onPressed: widget.viewModel.authBusy
                            ? null
                            : (_registerMode ? _register : _login),
                        icon: widget.viewModel.authBusy
                            ? const SizedBox(
                                width: 16,
                                height: 16,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                  color: Colors.white,
                                ),
                              )
                            : Icon(
                                _registerMode
                                    ? Icons.person_add_alt_1_rounded
                                    : Icons.login_rounded,
                              ),
                        label: Text(
                          _registerMode
                              ? (isBn ? 'অ্যাকাউন্ট তৈরি করুন' : 'Create account')
                              : (isBn ? 'লগইন করুন' : 'Sign in'),
                          style: const TextStyle(fontWeight: FontWeight.w800),
                        ),
                      ),
                    ),
                    TextButton(
                      key: const Key('customer_toggle_register_button'),
                      onPressed: widget.viewModel.authBusy
                          ? null
                          : () {
                              widget.viewModel.clearAuthError();
                              setState(() => _registerMode = !_registerMode);
                            },
                      child: Text(
                        _registerMode
                            ? (isBn
                                  ? 'ইতিমধ্যে অ্যাকাউন্ট আছে? লগইন'
                                  : 'Already have an account? Sign in')
                            : (isBn
                                  ? 'নতুন অ্যাকাউন্ট তৈরি করুন'
                                  : 'Create a customer account'),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        );
      },
    );
  }

  Widget _infoCard(String text, IconData icon) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: const Color(0xFFF8FAFC),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: const Color(0xFFE2E8F0)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 18, color: AppTheme.brandNavy),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              text,
              style: const TextStyle(
                fontSize: 12,
                height: 1.35,
                color: Color(0xFF334155),
              ),
            ),
          ),
        ],
      ),
    );
  }
}
