import '../../core/api_client.dart';

const paymentMethods = <(String, String)>[('cash', 'Cash'), ('card_pos', 'Card (POS machine)'), ('bank_transfer', 'Bank transfer')];

String methodLabel(String m) => paymentMethods.where((e) => e.$1 == m).map((e) => e.$2).firstOrNull ?? (m == 'gateway' ? 'Online payment' : m);

class InvoiceRow {
  InvoiceRow({required this.id, required this.status, required this.totalMinor, required this.balanceMinor, this.number, this.patientName, this.mrn, this.paymentStatus});

  factory InvoiceRow.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? Map<String, dynamic>.from(j['patient'] as Map) : null;
    return InvoiceRow(
      id: j['id'] as String,
      status: (j['status'] ?? '') as String,
      totalMinor: (j['total_minor'] as num?)?.toInt() ?? 0,
      balanceMinor: (j['balance_minor'] as num?)?.toInt() ?? 0,
      number: j['number'] as String?,
      patientName: p?['name'] as String?,
      mrn: p?['mrn'] as String?,
      paymentStatus: j['payment_status'] as String?,
    );
  }

  final String id;
  final String status;           // draft | issued | void
  final int totalMinor;
  final int balanceMinor;
  final String? number;
  final String? patientName;
  final String? mrn;
  final String? paymentStatus;   // paid | partial | unpaid (issued invoices)
}

class InvoiceLine {
  InvoiceLine({required this.id, required this.description, required this.quantity, required this.unitPriceMinor, required this.lineTotalMinor});

  factory InvoiceLine.fromJson(Map<String, dynamic> j) => InvoiceLine(
        id: j['id'] as String,
        description: (j['description'] ?? '') as String,
        quantity: double.tryParse('${j['quantity'] ?? 1}') ?? 1,
        unitPriceMinor: (j['unit_price_minor'] as num?)?.toInt() ?? 0,
        lineTotalMinor: (j['line_total_minor'] as num?)?.toInt() ?? 0,
      );

  final String id;
  final String description;
  final double quantity;
  final int unitPriceMinor;
  final int lineTotalMinor;
}

class PaymentLine {
  PaymentLine({required this.receipt, required this.method, required this.amountMinor, this.receivedAt, this.reference});

  factory PaymentLine.fromJson(Map<String, dynamic> j) => PaymentLine(
        receipt: (j['receipt_number'] ?? '') as String,
        method: (j['method'] ?? '') as String,
        amountMinor: (j['amount_minor'] as num?)?.toInt() ?? 0,
        receivedAt: DateTime.tryParse('${j['received_at'] ?? ''}')?.toLocal(),
        reference: j['reference'] as String?,
      );

  final String receipt;
  final String method;
  final int amountMinor;
  final DateTime? receivedAt;
  final String? reference;
}

class InvoiceDetail {
  InvoiceDetail({required this.row, required this.facilityId, required this.patientId, required this.subtotalMinor, required this.discountMinor, required this.paidMinor, required this.insurerMinor, required this.items, required this.payments, this.discountReason, this.voidReason});

  factory InvoiceDetail.fromJson(Map<String, dynamic> j) => InvoiceDetail(
        row: InvoiceRow.fromJson(j),
        facilityId: (j['facility_id'] ?? '') as String,
        patientId: (j['patient_id'] ?? '') as String,
        subtotalMinor: (j['subtotal_minor'] as num?)?.toInt() ?? 0,
        discountMinor: (j['discount_minor'] as num?)?.toInt() ?? 0,
        paidMinor: (j['paid_minor'] as num?)?.toInt() ?? 0,
        insurerMinor: (j['insurer_minor'] as num?)?.toInt() ?? 0,
        discountReason: j['discount_reason'] as String?,
        voidReason: j['void_reason'] as String?,
        items: [for (final i in (j['items'] as List? ?? const [])) InvoiceLine.fromJson(Map<String, dynamic>.from(i as Map))],
        payments: [for (final p in (j['payments'] as List? ?? const [])) PaymentLine.fromJson(Map<String, dynamic>.from(p as Map))],
      );

  final InvoiceRow row;
  final String facilityId;
  final String patientId;
  final int subtotalMinor;
  final int discountMinor;
  final int paidMinor;
  final int insurerMinor;
  final String? discountReason;
  final String? voidReason;
  final List<InvoiceLine> items;
  final List<PaymentLine> payments;

  bool get isDraft => row.status == 'draft';
  bool get isIssued => row.status == 'issued';
  int get balanceMinor => row.balanceMinor;
}

class BillableService {
  BillableService({required this.id, required this.name, required this.priceMinor, required this.active});

  factory BillableService.fromJson(Map<String, dynamic> j) => BillableService(id: j['id'] as String, name: (j['name'] ?? '') as String, priceMinor: (j['price_minor'] as num?)?.toInt() ?? 0, active: j['is_active'] != false);

  final String id;
  final String name;
  final int priceMinor;
  final bool active;
}

const chargeCategories = <(String, String)>[('consultation', 'Consultation'), ('lab', 'Laboratory'), ('imaging', 'Imaging'), ('pharmacy', 'Pharmacy'), ('procedure', 'Procedure'), ('bed', 'Bed'), ('other', 'Other')];

class BillingRepository {
  BillingRepository(this.api);

  final ApiClient api;

  /// [filter]: "unpaid" (issued with a balance), "draft", or null for everything.
  Future<List<InvoiceRow>> invoices({String? filter}) async {
    final res = await api.get('invoices', query: {if (filter == 'unpaid') 'unpaid': '1', if (filter == 'draft') 'status': 'draft'});
    return [for (final i in (res['data'] as List? ?? const [])) InvoiceRow.fromJson(Map<String, dynamic>.from(i as Map))];
  }

  Future<InvoiceDetail> invoice(String id) async => InvoiceDetail.fromJson(Map<String, dynamic>.from((await api.get('invoices/$id'))['data'] as Map));

  Future<InvoiceDetail> create({required String patientId, required String facilityId}) async =>
      InvoiceDetail.fromJson(Map<String, dynamic>.from((await api.post('invoices', body: {'patient_id': patientId, 'facility_id': facilityId}))['data'] as Map));

  Future<List<BillableService>> services() async {
    final res = await api.get('billable-services');
    return [for (final s in (res['data'] as List? ?? const [])) BillableService.fromJson(Map<String, dynamic>.from(s as Map))].where((s) => s.active).toList();
  }

  Future<void> addService(String invoiceId, String serviceId, String quantity) async => api.post('invoices/$invoiceId/items', body: {'type': 'service', 'source_id': serviceId, 'quantity': quantity});

  Future<void> addManual(String invoiceId, {required String description, required String category, required String quantity, required int unitPriceMinor}) async =>
      api.post('invoices/$invoiceId/items', body: {'type': 'manual', 'description': description.trim(), 'category': category, 'quantity': quantity, 'unit_price_minor': unitPriceMinor});

  Future<void> removeItem(String invoiceId, String itemId) async => api.delete('invoices/$invoiceId/items/$itemId');

  Future<void> setDiscount(String invoiceId, int amountMinor, String? reason) async => api.put('invoices/$invoiceId/discount', body: {'amount_minor': amountMinor, if (reason != null && reason.trim().isNotEmpty) 'reason': reason.trim()});

  Future<void> issue(String invoiceId) async => api.post('invoices/$invoiceId/issue');

  Future<void> voidInvoice(String invoiceId, String reason) async => api.post('invoices/$invoiceId/void', body: {'reason': reason.trim()});

  /// Records money received. [idempotencyKey] makes a retry safe: the same key can never charge twice, so a key must be reused when the
  /// outcome of an attempt is unknown (a lost connection) and replaced only after a definite answer.
  Future<bool> pay(String invoiceId, {required String method, required int amountMinor, String? reference, required String idempotencyKey}) async {
    final res = await api.post('invoices/$invoiceId/payments',
        body: {'method': method, 'amount_minor': amountMinor, if (reference != null && reference.trim().isNotEmpty) 'reference': reference.trim()}, headers: {'Idempotency-Key': idempotencyKey});
    return res['replayed'] == true;
  }
}
