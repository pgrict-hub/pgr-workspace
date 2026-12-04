OG Workspace — PDF viewer for Android phones (bundled since v3.17.1)

Android Chrome cannot show a PDF inside a web page, so the phone app draws PDFs with Mozilla pdf.js 3.11.174
(legacy build, Apache License 2.0 — LICENSE-pdfjs.txt). Nothing to install: the files are in this folder.

  pdf.min.js, pdf.worker.min.js   the viewer
  standard_fonts/                 font data for PDFs that do not embed their fonts (e.g. job orders made by OG);
                                  Foxit / Liberation fonts under their own licences (LICENSE_FOXIT, LICENSE_LIBERATION)
  fonts.php                       serves those fonts (IIS does not know the .pfb type; no web.config change needed)

Pages are drawn only when they come near the screen and released when far away, so long scans do not exhaust
a phone's memory. iPhones/iPads and computers show PDFs natively and do not use these files.
