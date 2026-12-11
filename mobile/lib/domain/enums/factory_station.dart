/// Factory production-line station contexts understood by the backend.
enum FactoryStation {
  /// Incoming quality-control check.
  qcCheck('qc_check', 'QC Check', 'কিউসি চেক'),

  /// Label application / reprint inspection.
  labeling('labeling', 'Labeling', 'লেবেলিং'),

  /// Carton packing and pallet sealing.
  cartonPacking('carton_packing', 'Carton Packing', 'কার্টন প্যাকিং'),

  /// Dispatch / loading dock verification.
  dispatch('dispatch', 'Dispatch', 'ডিসপ্যাচ');

  const FactoryStation(this.apiValue, this.labelEn, this.labelBn);

  /// Backend `station_context` value.
  final String apiValue;

  /// English label.
  final String labelEn;

  /// Bangla label.
  final String labelBn;
}
