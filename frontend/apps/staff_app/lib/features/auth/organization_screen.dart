import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';

class OrganizationScreen extends StatelessWidget {
  const OrganizationScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    return Scaffold(
      appBar: AppBar(title: const Text('Choose organization'), actions: [TextButton(style: TextButton.styleFrom(foregroundColor: Colors.white), onPressed: session.logout, child: const Text('Sign out'))]),
      body: ListView(
        children: [
          for (final m in session.memberships)
            ListTile(
              leading: const Icon(Icons.local_hospital_outlined),
              title: Text(m.organizationName),
              subtitle: Text(m.roles.join(', ')),
              onTap: () => session.selectOrganization(m.organizationId),
            ),
        ],
      ),
    );
  }
}
