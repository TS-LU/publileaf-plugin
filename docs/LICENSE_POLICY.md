# License and distribution

Project author: Tom Schockmel

PubliLeaf source and original project materials are intended for GPL-2.0-or-later distribution, subject to the included LICENSE and any documented third-party notices. The first public release must include license headers and license metadata.

## Why GPL-2.0-or-later

WordPress itself uses GPL version 2 or later; the official plugin directory strongly recommends the same license and requires GPL-compatible code, data, and images. GPL is copyleft for redistributed covered derivative works. It allows private and commercial use, modification, redistribution and sale under license conditions. It is not a noncommercial license. Do not promise to prevent commercial forks or to force every hosted private modification to be published; ordinary GPL does not impose an AGPL network-source obligation.

Publication content supplied by users (their EPUB/PDF/CBZ manuscripts, images, cover art, metadata and purchased file copies) is not automatically licensed under the plugin's GPL. Creators retain their own rights and choose their own publication terms. Repository contains only authorized original or appropriately licensed fictional assets.

## Plugin and contributor requirements

- Plugin header: Author: Tom Schockmel; License: GPL-2.0-or-later; Text Domain: publileaf. Use the actual project URL; do not invent Author URI, third-party endorsement or release date.
- Do not require commercial plugins, external conversion, certification fees or remote proprietary services. Hosting/payment fees remain outside plugin policy.
- Maintain dependency inventory with name, pinned version, SPDX identifier, source, role/where distributed, notices, maintenance assessment and compatibility conclusion. Include required licenses/notices and source/offer obligations for bundled distribution. Review font/icon/image licensing as well. The current inventory is [DEPENDENCIES.md](DEPENDENCIES.md).
- External host packages such as PDF processors require clearly documented system prerequisites and licenses. No bundled proprietary binaries, paid parser or remote executable downloads at activation.
- Bundled: PDF.js (`pdfjs-dist` 6.5.438, Apache-2.0, https://github.com/mozilla/pdf.js) in `src/Pdf/vendor/pdfjs`, used to render PDF pages in the author's browser. Its character maps, the Foxit fonts and the JBIG2 and OpenJPEG decoders carry their own license files next to them. The substitute sans fonts are Liberation Sans 2.1.5 (OFL-1.1) instead of the GPLv2-only 1.07 files that PDF.js ships. The minified builds include core-js (MIT), whose text is in `LICENSE_CORE_JS`. Because Apache-2.0 is not compatible with GPLv2-only, a distribution that includes it relies on the "or later" option (GPLv3). This has not had a legal review.
- Apache-2.0 libraries (e.g. qpdf and PDF.js) need careful distribution review: generally compatible with GPLv3, not GPLv2-only; “or later” permits using GPLv3 for appropriately combined works, but verify how code is combined and all distribution obligations. Do not assume WordPress.org approval; choose separate system tools or compatible libraries where appropriate. Assess actual versions; no license change solely from an unimplemented candidate.
- Require contribution authorization and GPL-2.0-or-later licensing for accepted project contributions. Confirm name/logo rights and third-party compatibility before expanding visibility.

References: [WordPress license](https://wordpress.org/about/license/), [WordPress.org plugin guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/), [Free Software Foundation GPL FAQ](https://www.gnu.org/licenses/gpl-faq.html), [license compatibility](https://www.gnu.org/licenses/license-list.html), [GPLv3 guide](https://www.gnu.org/licenses/quick-guide-gplv3.html). This is a project distribution policy, not legal advice.
