import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app.dart' show OfflineScope;
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../l10n/tr.dart';
import '../records/records_screens.dart';
import '../appointments/appointment_list_screen.dart';
import '../billing/invoice_list_screen.dart';
import '../devices/device_screen.dart';
import '../pharmacy/pharmacy_queue_screen.dart';
import '../patients/patient_search_screen.dart';
import '../../offline/offline_manager.dart';
import '../offline/offline_screen.dart';
import '../queues/queue_list_screen.dart';

class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final m = session.current!;
    return Scaffold(
      appBar: AppBar(
        title: Text(m.organizationName),
        actions: [
          if (session.memberships.length > 1) IconButton(tooltip: tr(context).switchOrganization, icon: const Icon(Icons.swap_horiz), onPressed: () => _confirmLosingOfflineData(context, 'Switching organization', session.switchOrganization)),
          IconButton(tooltip: tr(context).signOut, icon: const Icon(Icons.logout), onPressed: () => _confirmLosingOfflineData(context, 'Signing out', session.logout)),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          ColorBand(title: tr(context).homeHello(session.userName ?? ''), subtitle: m.roles.join(' · ')),
          const SizedBox(height: 16),
          // Only what this person may use. The server enforces the same rules; this just avoids showing dead ends.
          if (session.can('patients.view'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.people_alt_outlined, SaloraColors.teal),
                title: Text(tr(context).patients),
                subtitle: Text(tr(context).patientsHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const PatientSearchScreen())),
              ),
            ),
          if (session.can('appointments.view'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.event_available_outlined, SaloraColors.blue),
                title: const Text('Appointments'),
                subtitle: const Text('Book, confirm and check in'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AppointmentListScreen())),
              ),
            ),
          if (session.can('appointments.view'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.format_list_numbered, SaloraColors.violet),
                title: const Text('Queues'),
                subtitle: const Text('Who is waiting, called and in service'),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const QueueListScreen())),
              ),
            ),
          // Offline mode serves vital signs (nurses, doctors), registration and check-in (front desk). The device must be allowed to hold patients.
          if (session.can('patients.view') && (session.can('vitals.record') || session.can('patients.register') || session.can('queues.manage'))) const _OfflineTile(),
          if (session.can('billing.view'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.receipt_long_outlined, SaloraColors.violet),
                title: const Text('Billing'),
                subtitle: Text(tr(context).billingHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const InvoiceListScreen())),
              ),
            ),
          if (session.can('prescriptions.dispense'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.local_pharmacy_outlined, SaloraColors.green),
                title: Text(tr(context).pharmacy),
                subtitle: Text(tr(context).pharmacyHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const PharmacyQueueScreen())),
              ),
            ),
          if (session.can('referrals.manage'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.forward_to_inbox_outlined, SaloraColors.blue),
                title: Text(tr(context).referrals),
                subtitle: Text(tr(context).referralsHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ReferralListScreen())),
              ),
            ),
          if (session.can('pharmacy.manage'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.receipt_long_outlined, SaloraColors.amber),
                title: Text(tr(context).counterSales),
                subtitle: Text(tr(context).counterSalesHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const SalesListScreen())),
              ),
            ),
          if (session.can('insurance.manage'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.health_and_safety_outlined, SaloraColors.teal),
                title: Text(tr(context).insurance),
                subtitle: Text(tr(context).insuranceHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const InsuranceScreen())),
              ),
            ),
          if (session.can('sync.devices.manage'))
            Card(
              child: ListTile(
                leading: const ToneIcon(Icons.phonelink_lock_outlined, SaloraColors.violet),
                title: Text(tr(context).phones),
                subtitle: Text(tr(context).phonesHint),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const DeviceScreen())),
              ),
            ),
          if (!session.can('patients.view') && !session.can('appointments.view') && !session.can('vitals.record') && !session.can('patients.register') && !session.can('queues.manage') && !session.can('sync.devices.manage') && !session.can('prescriptions.dispense') && !session.can('billing.view') && !session.can('referrals.manage') && !session.can('pharmacy.manage') && !session.can('insurance.manage'))
            Padding(
              padding: const EdgeInsets.only(top: 24),
              child: Text(tr(context).noScreens),
            ),
        ],
      ),
    );
  }
}

/// Shown only when the build supports offline mode (the web build and most tests do not provide a manager).
class _OfflineTile extends StatelessWidget {
  const _OfflineTile();

  @override
  Widget build(BuildContext context) {
    final manager = OfflineScope.of(context);
    if (manager == null) return const SizedBox.shrink();
    return ListenableBuilder(
      listenable: manager,
      builder: (context, _) => Card(
        child: ListTile(
          leading: const ToneIcon(Icons.cloud_off_outlined, SaloraColors.amber),
          title: const Text('Offline mode'),
          subtitle: Text(manager.state == OfflineState.ready 
              ? '${manager.unsentCount} waiting to be sent${manager.needsAttentionCount > 0 ? ' · ${manager.needsAttentionCount} need attention' : ''}'
              : 'Record vital signs, register patients and check in without a connection'),
          trailing: const Icon(Icons.chevron_right),
          onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OfflineScreen(manager: manager))),
        ),
      ),
    );
  }
}

/// Signing out (or changing organization) erases the offline data on this phone. If readings are still waiting to be accepted by the server
/// they would be lost, so say so first.
Future<void> _confirmLosingOfflineData(BuildContext context, String what, FutureOr<void> Function() proceed) async {
  final manager = OfflineScope.of(context);
  final waiting = manager?.outboxTotal ?? 0;
  if (waiting == 0) {
    await proceed();
    return;
  }
  final ok = await showDialog<bool>(
    context: context,
    builder: (_) => AlertDialog(
      title: Text('$what will erase $waiting reading(s)'),
      content: const Text('Readings saved offline have not all been accepted by the server yet. Connect and sync first if you can. If you continue, they are lost for good.'),
      actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Continue anyway'))],
    ),
  );
  if (ok == true) await proceed();
}
