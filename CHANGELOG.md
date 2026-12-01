# Changelog

## 1.0.2 - 2026-12-01

- The package description now starts with the extension's title ("Title - Description"), the form the
  TYPO3 Extension Repository reads its title from. No change in the code.

## 1.0.1 - 2026-12-01

- Uploaded videos (with "Convert uploaded videos to MP4" on) no longer get an MP4 _next to_ them
  while content keeps pointing at the MOV, which most browsers play badly or not at all. The MP4
  now takes the video's place: same file record (uid), so every content element, record and link
  that uses the video shows the MP4, with its title, description and alternative text. The
  original is kept next to it as a file of its own (`clip.mov` → `clip.mp4` plus the kept
  `clip.mov`), as before nothing is deleted.
- The swap streams the file through TYPO3's File Abstraction Layer (no file passes through PHP's
  memory), so it works for videos of any size and on any storage driver.
- When a field that uses the video does not allow MP4 files, TYPO3 would remove the video from
  that record the next time it is saved; then the MP4 is added next to the video as before, and the
  module lists that conversion as a new file.
- The setting is now called "Convert uploaded videos to MP4" (same key, `convertVideosOnUpload`;
  nothing to change). Documents keep getting a PDF next to them: a link to a Word file still works,
  and a site may offer the editable file on purpose.
- Conversions queued by 1.0.0 finish as they were queued (an MP4 next to the video).

## 1.0.0 - 2026-11-22 (built, never published)

- First release: HEIC and RAW photos become JPEGs on upload, MP4 copies of videos, PDF copies of
  documents, "Convert with Converter Studio…" in the file list's context menu, the
  Media > Converter Studio module, and the `converterstudio:work` / `converterstudio:convert`
  commands. TYPO3 13.4 and 14.3.
