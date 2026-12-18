# Changelog

## 1.1.0

- Simpler picker: one top bar (section switch, search, one sort menu, Upload), no side tree or empty details column; details show only while one file is selected; the footer holds the selection and Choose.
- Drop files anywhere in the window; one progress bar for the whole batch; uploaded files are selected when they land.
- Enter chooses, Esc clears the selection then closes the picker.
- Dark mode follows the OS; `?theme=light|dark` forces it. The theme toggle is gone.

## v1.0.0 - 2026-12-17

- First release: images / videos / files sections over the public disk (CKFinder-compatible folders), folder tree, search, sort, multi-select, drag-and-drop upload and move, chunked uploads, image editor (crop, rotate, resize), thumbnails in hidden `.thumbs/`, picker mode.
- CKEditor 4 browse and quick upload (legacy `callFunction` and JSON), CKEditor 5 plugin, Tiptap extension, `ApexFinder.popup()` for image inputs.
- `apexfinder:doctor` command; Vietnamese and English locales.
