import 'package:flutter/material.dart';

import '../../core/parts.dart';

/// Who a new patient is. The same questions whether or not there is a connection.
class PersonFields extends StatelessWidget {
  const PersonFields({super.key, required this.first, required this.middle, required this.last, required this.dob, required this.sex, required this.onSex, required this.onPickDate});

  final TextEditingController first, middle, last, dob;
  final String sex;
  final ValueChanged<String> onSex;
  final VoidCallback onPickDate;

  @override
  Widget build(BuildContext context) {
    Widget name(TextEditingController c, String label) => Padding(padding: const EdgeInsets.only(bottom: 14), child: TextField(controller: c, textCapitalization: TextCapitalization.words, textInputAction: TextInputAction.next, decoration: InputDecoration(labelText: label)));
    return Panel(children: [
      const PanelTitle('Who they are'),
      const SizedBox(height: 8),
      name(first, 'First name'),
      name(middle, 'Middle name (optional)'),
      name(last, 'Last name'),
      TextField(
        controller: dob,
        keyboardType: TextInputType.datetime,
        decoration: InputDecoration(labelText: 'Date of birth (year-month-day)', hintText: '1990-04-23', suffixIcon: IconButton(tooltip: 'Pick a date', icon: const Icon(Icons.calendar_month_outlined), onPressed: onPickDate)),
      ),
      const SizedBox(height: 14),
      const Text('Sex'),
      const SizedBox(height: 4),
      Choices(options: const [('female', 'Female'), ('male', 'Male'), ('other', 'Other'), ('unknown', 'Unknown')], value: sex, onChanged: onSex),
    ]);
  }
}
