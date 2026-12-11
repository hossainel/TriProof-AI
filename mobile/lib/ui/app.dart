import 'dart:async';

import 'package:flutter/material.dart';
import 'package:triproof_ai_scanner/core/constants/app_theme.dart';
import 'package:triproof_ai_scanner/data/services/feedback_service.dart';
import 'package:triproof_ai_scanner/ui/core/widgets/retroactive_alert_banner.dart';
import 'package:triproof_ai_scanner/ui/core/widgets/top_status_bar.dart';
import 'package:triproof_ai_scanner/ui/features/alerts/alerts_center_screen.dart';
import 'package:triproof_ai_scanner/ui/features/auth/factory_login_screen.dart';
import 'package:triproof_ai_scanner/ui/features/history/scan_history_screen.dart';
import 'package:triproof_ai_scanner/ui/features/home/home_scanner_screen.dart';
import 'package:triproof_ai_scanner/ui/view_models/app_view_model.dart';

/// Root widget for both installable products (`factory` and `customer`).
class TriProofApp extends StatelessWidget {
  /// Creates [TriProofApp].
  const TriProofApp({
    super.key,
    required this.viewModel,
    required this.feedbackService,
  });

  /// Central reactive application state.
  final AppViewModel viewModel;

  /// Feedback service forwarded to the guided camera scanner.
  final FeedbackService feedbackService;

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: viewModel.appMode.productName,
      debugShowCheckedModeBanner: false,
      theme: AppTheme.buildLightTheme(),
      home: _AppGate(
        viewModel: viewModel,
        feedbackService: feedbackService,
      ),
    );
  }
}

/// Enforces the mandatory factory login before the operational shell renders.
class _AppGate extends StatelessWidget {
  const _AppGate({
    required this.viewModel,
    required this.feedbackService,
  });

  final AppViewModel viewModel;
  final FeedbackService feedbackService;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: viewModel,
      builder: (context, _) {
        if (!viewModel.isInitialized) {
          return const Scaffold(
            body: Center(child: CircularProgressIndicator()),
          );
        }

        if (viewModel.appMode.isFactory && !viewModel.isFactoryAuthenticated) {
          return FactoryLoginScreen(viewModel: viewModel);
        }

        return TriProofShell(
          viewModel: viewModel,
          feedbackService: feedbackService,
        );
      },
    );
  }
}

/// Primary 3-tab shell hosting Scanner Home, Scan History, and Alerts Center
/// beneath the persistent bilingual status top-bar and retroactive warning banner.
class TriProofShell extends StatefulWidget {
  /// Creates [TriProofShell].
  const TriProofShell({
    super.key,
    required this.viewModel,
    required this.feedbackService,
  });

  /// Central ViewModel.
  final AppViewModel viewModel;

  /// Feedback service.
  final FeedbackService feedbackService;

  @override
  State<TriProofShell> createState() => _TriProofShellState();
}

class _TriProofShellState extends State<TriProofShell> {
  int _selectedIndex = 0;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: widget.viewModel,
      builder: (context, _) {
        final s = widget.viewModel.strings;
        final banner = widget.viewModel.activeBannerAlert;
        final unread = widget.viewModel.unreadNotificationCount;

        return Scaffold(
          appBar: TopStatusBar(viewModel: widget.viewModel),
          body: Column(
            children: [
              if (banner != null)
                RetroactiveAlertBanner(
                  alert: banner,
                  language: widget.viewModel.language,
                  onInspectAlerts: () {
                    setState(() => _selectedIndex = 2);
                  },
                  onDismiss: widget.viewModel.dismissBannerAlert,
                ),
              Expanded(
                child: IndexedStack(
                  index: _selectedIndex,
                  children: [
                    HomeScannerScreen(
                      viewModel: widget.viewModel,
                      feedbackService: widget.feedbackService,
                    ),
                    ScanHistoryScreen(viewModel: widget.viewModel),
                    AlertsCenterScreen(viewModel: widget.viewModel),
                  ],
                ),
              ),
            ],
          ),
          bottomNavigationBar: NavigationBar(
            selectedIndex: _selectedIndex,
            onDestinationSelected: (index) {
              setState(() => _selectedIndex = index);
              if (index == 1) {
                unawaited(widget.viewModel.refreshHistory());
              }
            },
            destinations: [
              NavigationDestination(
                icon: const Icon(Icons.qr_code_scanner_outlined),
                selectedIcon: const Icon(Icons.qr_code_scanner_rounded),
                label: s.tabScanner,
              ),
              NavigationDestination(
                icon: const Icon(Icons.history_outlined),
                selectedIcon: const Icon(Icons.history_rounded),
                label: s.tabHistory,
              ),
              NavigationDestination(
                icon: Badge(
                  isLabelVisible: unread > 0,
                  label: Text('$unread'),
                  child: const Icon(Icons.notifications_outlined),
                ),
                selectedIcon: Badge(
                  isLabelVisible: unread > 0,
                  label: Text('$unread'),
                  child: const Icon(Icons.notifications_rounded),
                ),
                label: s.tabAlerts,
              ),
            ],
          ),
        );
      },
    );
  }
}
