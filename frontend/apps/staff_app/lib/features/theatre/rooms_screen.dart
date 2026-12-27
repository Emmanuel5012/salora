import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../wards/ward_repository.dart' show facilityNames;
import 'theatre_repository.dart';

typedef _Rooms = ({List<Room> rooms, Map<String, String> places});

/// The rooms in which operations are planned, for whoever sets up the hospital.
class RoomsScreen extends StatefulWidget {
  const RoomsScreen({super.key, this.repository});

  final TheatreRepository? repository;

  @override
  State<RoomsScreen> createState() => _RoomsScreenState();
}

class _RoomsScreenState extends State<RoomsScreen> with Busy {
  _Rooms? _all;
  String? _error, _said;

  TheatreRepository get _repo => widget.repository ?? TheatreRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final rooms = await _repo.rooms(), places = await facilityNames(_repo.api);
      if (mounted) {
        setState(() {
          _all = (rooms: rooms, places: places);
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _edit([Room? room]) async {
    final said = await showDialog<String>(context: context, builder: (_) => _RoomDialog(repository: _repo, places: _all!.places, room: room));
    if (said == null || !mounted) return;
    setState(() => _said = said);
    await _load();
  }

  Future<void> _open(Room r) async {
    if (r.open) {
      final sure = await ask(context, title: 'Close ${r.name}?', text: 'Nothing new can be planned there. What is planned already stays, until somebody moves it to another room.', yes: 'Close the room');
      if (!sure || !mounted) return;
    }
    await run(() async {
      await _repo.changeRoom(r.id, open: !r.open);
      _said = r.open ? '${r.name} is closed for new operations.' : 'Operations can be planned in ${r.name} again.';
    });
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final all = _all;
    return WorkScreen(
      title: 'Theatre rooms',
      icon: Icons.add,
      label: 'Add a room',
      onPressed: all == null ? null : () => _edit(),
      body: ScreenList(wide: true, underButton: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        problemBanner(),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (all == null && _error == null) const Placeholders(),
        if (all != null && all.rooms.isEmpty) const Empty(icon: Icons.meeting_room_outlined, title: 'No rooms yet.', text: 'An operation is always planned in a room, so add the first one.'),
        if (all != null && all.rooms.isNotEmpty)
          Rows(titleHead: 'Room', stateHead: 'State', children: [
            for (final r in all.rooms)
              RowCard(
                quiet: !r.open,
                title: r.name,
                text: all.places.length > 1 ? all.places[r.facilityId] : null,
                pills: [r.open ? const Pill('In use', SaloraColors.green, icon: Icons.check) : const Pill('Closed', SaloraColors.muted, icon: Icons.block)],
                actions: [
                  TextButton(onPressed: busy ? null : () => _edit(r), child: Text('Rename', semanticsLabel: 'Rename ${r.name}')),
                  TextButton(onPressed: busy ? null : () => _open(r), child: Text(r.open ? 'Close' : 'Open again', semanticsLabel: '${r.open ? 'Close' : 'Open again'}: ${r.name}')),
                ],
              ),
          ]),
      ]),
    );
  }
}

class _RoomDialog extends StatefulWidget {
  const _RoomDialog({required this.repository, required this.places, this.room});

  final TheatreRepository repository;
  final Map<String, String> places;
  final Room? room;

  @override
  State<_RoomDialog> createState() => _RoomDialogState();
}

class _RoomDialogState extends State<_RoomDialog> with Busy {
  late final _name = TextEditingController(text: widget.room?.name);
  late String? _place = widget.room?.facilityId ?? (widget.places.length == 1 ? widget.places.keys.first : null);

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _save() => run(() async {
        final name = _name.text.trim(), room = widget.room;
        room == null ? await widget.repository.addRoom(_place!, name) : await widget.repository.changeRoom(room.id, name: name);
        if (mounted) Navigator.pop(context, room == null ? '$name was added.' : '${room.name} is called $name now.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(
        title: widget.room == null ? 'Add a room' : 'Rename ${widget.room!.name}',
        yes: widget.room == null ? 'Add' : 'Save',
        busy: busy,
        onYes: _place == null || _name.text.trim().length < 2 ? null : _save,
        children: [
          problemBanner(),
          TextField(controller: _name, autofocus: true, maxLength: 100, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Name', hintText: 'Theatre 1')),
          if (widget.room == null && widget.places.length > 1) ...[
            const SizedBox(height: 8),
            DropdownButtonFormField<String>(
              value: _place,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Where'),
              items: [for (final f in widget.places.entries) DropdownMenuItem(value: f.key, child: Text(f.value, overflow: TextOverflow.ellipsis))],
              onChanged: (v) => setState(() => _place = v),
            ),
          ],
        ],
      );
}
