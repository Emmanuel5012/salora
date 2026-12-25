import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';

class OrganizationScreen extends StatelessWidget {
  const OrganizationScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    return Scaffold(
      appBar: AppBar(title: const Text('Choose organization'), actions: [TextButton(onPressed: session.logout, child: const Text('Sign out'))]),
      body: ScreenList(children: [
        const Padding(padding: EdgeInsets.only(bottom: 16), child: Text('You work at more than one organization. Which one are you working for now?')),
        for (final m in session.memberships) RowCard(leading: Initials(m.organizationName), title: m.organizationName, text: m.roles.join(', '), onTap: () => session.selectOrganization(m.organizationId)),
      ]),
    );
  }
}
