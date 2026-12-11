/// Which installable TriProof Android product is running.
///
/// Both products share the same Ed25519/QR/SQLCipher core; only the entrypoint,
/// authentication gate, scan actor semantics and Android applicationId differ.
enum AppMode {
  /// Scope 1 factory operations: mandatory worker login, non-ownership scans.
  factory,

  /// Scope 2 customer verification: guest-first with optional account.
  customer;

  /// Whether this install is the factory operations app.
  bool get isFactory => this == AppMode.factory;

  /// Whether this install is the customer verification app.
  bool get isCustomer => this == AppMode.customer;

  /// Human-readable product name used in the UI.
  String get productName => switch (this) {
        AppMode.factory => 'TriProof Factory',
        AppMode.customer => 'TriProof Customer',
      };

  /// Android application id expected for this flavor.
  String get applicationId => switch (this) {
        AppMode.factory => 'com.triproof.factory',
        AppMode.customer => 'com.triproof.customer',
      };

  /// Backend scan actor type used for uploads from this app.
  String get scanActorType => switch (this) {
        AppMode.factory => 'factory_worker',
        AppMode.customer => 'customer_guest',
      };
}
