import 'package:flutter/material.dart';
import 'package:triproof_ai_scanner/core/constants/app_theme.dart';
import 'package:triproof_ai_scanner/data/services/auth_service.dart';
import 'package:triproof_ai_scanner/data/services/factory_pairing_service.dart';
import 'package:triproof_ai_scanner/domain/enums/app_language.dart';
import 'package:triproof_ai_scanner/ui/view_models/app_view_model.dart';

/// Factory Scope 1 tool that verifies an outer box + inner seal pair.
class PairLabelsScreen extends StatefulWidget {
  /// Creates a [PairLabelsScreen].
  const PairLabelsScreen({
    super.key,
    required this.viewModel,
    this.pairingService,
  });

  /// Central view model (factory session + station).
  final AppViewModel viewModel;

  /// Injectable client for tests.
  final FactoryPairingService? pairingService;

  @override
  State<PairLabelsScreen> createState() => _PairLabelsScreenState();
}

class _PairLabelsScreenState extends State<PairLabelsScreen> {
  late final FactoryPairingService _service;
  final TextEditingController _outerController = TextEditingController();
  final TextEditingController _innerController = TextEditingController();
  PairingResult? _result;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _service = widget.pairingService ?? FactoryPairingService();
  }

  @override
  void dispose() {
    _outerController.dispose();
    _innerController.dispose();
    super.dispose();
  }

  Future<void> _check() async {
    FocusScope.of(context).unfocus();
    final session = widget.viewModel.authSession;
    if (session == null || !session.isFactoryRole) {
      setState(() => _error = 'Factory login is required.');
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
      _result = null;
    });

    try {
      final result = await _service.pair(
        baseUrl: widget.viewModel.serverBaseUrl,
        session: session,
        outerSerial: _outerController.text,
        innerSerial: _innerController.text,
        stationId: widget.viewModel.factoryStation.apiValue,
      );
      if (!mounted) return;
      setState(() => _result = result);
    } on AuthException catch (e) {
      if (!mounted) return;
      setState(() => _error = e.message);
    } catch (_) {
      if (!mounted) return;
      setState(() => _error = 'Unable to reach the pairing service.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final isBn = widget.viewModel.language == AppLanguage.bangla;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          isBn ? 'আউটার + ইনার মিলান' : 'Combine / Pair Outer + Inner',
          style: const TextStyle(fontWeight: FontWeight.w800),
        ),
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              color: AppTheme.repeatOwnerSurface,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(
                color: AppTheme.repeatOwnerBlue.withValues(alpha: 0.3),
              ),
            ),
            child: Row(
              children: [
                const Icon(Icons.shield_outlined, color: AppTheme.repeatOwnerBlue),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    isBn
                        ? 'অপারেশনাল পেয়ারিং — গ্রাহকের মালিকানা দাবি করে না'
                        : 'Operational pairing — does not claim customer ownership',
                    style: const TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                      color: AppTheme.brandNavy,
                    ),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          DropdownButtonFormField<String>(
            initialValue: widget.viewModel.factoryStation.apiValue,
            decoration: const InputDecoration(labelText: 'Station'),
            items: [
              for (final station in widget.viewModel.factoryStations)
                DropdownMenuItem(
                  value: station.apiValue,
                  child: Text(station.labelEn),
                ),
            ],
            onChanged: (value) {
              if (value == null) return;
              final station = widget.viewModel.factoryStations.firstWhere(
                (candidate) => candidate.apiValue == value,
              );
              widget.viewModel.setFactoryStation(station);
              setState(() {});
            },
          ),
          const SizedBox(height: 12),
          TextField(
            key: const Key('pairing_outer_field'),
            controller: _outerController,
            maxLines: 2,
            autocorrect: false,
            enableSuggestions: false,
            style: const TextStyle(fontFamily: 'monospace', fontSize: 12),
            decoration: const InputDecoration(
              labelText: 'Step 1 — Outer box QR / serial',
              hintText: 'DHK04-M01-B202611-000001|2026-11-01|2028-11-01',
              prefixIcon: Icon(Icons.qr_code_2_rounded),
            ),
          ),
          const SizedBox(height: 10),
          TextField(
            key: const Key('pairing_inner_field'),
            controller: _innerController,
            maxLines: 3,
            autocorrect: false,
            enableSuggestions: false,
            style: const TextStyle(fontFamily: 'monospace', fontSize: 11),
            decoration: const InputDecoration(
              labelText: 'Step 2 — Inner seal QR / signature',
              hintText: 'Base64 Ed25519 signature',
              prefixIcon: Icon(Icons.qr_code_scanner_rounded),
            ),
          ),
          const SizedBox(height: 14),
          SizedBox(
            height: 48,
            child: FilledButton.icon(
              key: const Key('pairing_check_button'),
              onPressed: _busy ? null : _check,
              icon: _busy
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: Colors.white,
                      ),
                    )
                  : const Icon(Icons.link_rounded),
              label: Text(
                _busy
                    ? (isBn ? 'যাচাই হচ্ছে...' : 'Checking...')
                    : (isBn ? 'পেয়ার যাচাই করুন' : 'Verify pairing'),
                style: const TextStyle(fontWeight: FontWeight.w800),
              ),
            ),
          ),
          if (_error != null) ...[
            const SizedBox(height: 14),
            _feedbackCard(
              matched: false,
              title: 'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR',
              body: _error!,
            ),
          ],
          if (_result != null) ...[
            const SizedBox(height: 14),
            _feedbackCard(
              matched: _result!.matched,
              title: _result!.matched
                  ? 'PAIRING VERIFIED — MATCHED'
                  : 'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR',
              body: [
                if (_result!.factoryId != null)
                  'Factory ${_result!.factoryId} · Machine ${_result!.machineId} · Batch ${_result!.batchId} · Unit ${_result!.unitNumber}',
                if (_result!.pairedAt != null)
                  'Recorded ${_result!.pairedAt!.toLocal()}',
              ].join('\n'),
            ),
          ],
        ],
      ),
    );
  }

  Widget _feedbackCard({
    required bool matched,
    required String title,
    required String body,
  }) {
    final color = matched ? AppTheme.genuineGreen : AppTheme.alertRed;
    return Container(
      key: const Key('pairing_result_card'),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: color.withValues(alpha: 0.4)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(
                matched ? Icons.verified_rounded : Icons.gpp_bad_rounded,
                color: color,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  title,
                  style: TextStyle(
                    fontWeight: FontWeight.w900,
                    color: color,
                    fontSize: 13,
                  ),
                ),
              ),
            ],
          ),
          if (body.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(
              body,
              style: const TextStyle(fontSize: 12, height: 1.4),
            ),
          ],
        ],
      ),
    );
  }
}
