import 'offline_models.dart';
import 'vault.dart';

/// The offline data in memory, persisted to the [Vault] after every change.
///
/// Two rules keep it safe when several things happen at once (a sync running while the phone locks, a reading being saved while a sync
/// writes, a sign-out during a sync):
///  * writes are queued one at a time, each carrying a snapshot taken when it was requested;
///  * every lock, load and wipe bumps [generation]. A queued write (or a sync that started earlier) whose generation is out of date
///    is dropped, so it can never put erased data back on disk or write empty data over a real outbox.
class OfflineStore {
  OfflineStore(this.vault);

  final Vault vault;
  OfflineData data = OfflineData();

  /// Increases whenever the in-memory data is replaced, discarded or erased.
  int generation = 0;

  Future<void> _tail = Future<void>.value();

  /// Returns false when the stored data was unreadable; it is then destroyed rather than trusted.
  Future<bool> load() async {
    try {
      final raw = await vault.read();
      data = raw == null ? OfflineData() : OfflineData.fromJson(raw);
      generation++;
      return true;
    } catch (_) {
      await wipe();
      return false;
    }
  }

  /// Persists the data as it is NOW. Completes when written (or dropped because the data was locked or erased meanwhile).
  Future<void> save() {
    final gen = generation;
    final snapshot = data.toJson();
    final done = _tail.then((_) async {
      if (gen != generation) return;
      await vault.write(snapshot);
    });
    _tail = done.catchError((Object _) {});     // one failed write must not jam the queue
    return done;
  }

  /// Forgets the data in memory (the encrypted copy stays on disk). In-flight work for the old data is cancelled.
  void discard() {
    generation++;
    data = OfflineData();
  }

  Future<void> wipe() async {
    generation++;
    data = OfflineData();
    try {
      await _tail;
    } catch (_) {}
    await vault.destroy();
  }
}
