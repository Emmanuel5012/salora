import 'dart:typed_data';

typedef ChosenFile = ({String name, int size, Future<Uint8List> Function() read});

const canUseFiles = false;

Future<ChosenFile?> chooseFile({required String kinds}) async => null;

void openFile(String name, String mime, Uint8List bytes) {}
