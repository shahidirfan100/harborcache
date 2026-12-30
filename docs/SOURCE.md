# Source and licensing

HarborCache is a modified GPLv3 derivative of a GPL-licensed Redis object-cache engine. The original project, its authors and the modification notice are recorded in `LICENSE.md`; that attribution is retained because the license requires it. All inherited code remains under GPLv3, and the license text is reproduced in full in `LICENSE.md`.

The drop-in and plugin carry their own headers and the GPL license URI. Third-party notices remain with the bundled libraries.

Original additions: HarborCache branding, dashboard, configuration bridge, advanced cache subclass, namespace invalidation, typed value codec, split-alloptions implementation, protected administration forms and guarded lifecycle controls.

HarborCache was developed for the author's websites and their administration needs. Its additions do not make the inherited engine independently authored. A future independent engine is a separate project proposal; existing source attribution and license notices remain applicable to retained code.

The HarborCache name is a working product identity. Trademark availability, plugin-directory slug availability and directory acceptance have not been established.

## Bundled Redis client (1.9.3)

Predis 3.9.0 (MIT, upstream 96e4f89bcf20ddb516b124d77f7138b8e9a8e330) uses the StreamInterface from psr/http-message 2.0 (MIT, 402d35bcb92c70c026d1a6a9883f06b2ead23d71). Both licenses are bundled. Only StreamInterface is needed. Its namespace and five Predis imports use HarborCache\\Vendor to avoid changing another plugin's installed PSR interface. The bundled autoload.php requires this interface. The upstream package sources passed Composer audit before packaging.
