# Bundled libraries

Used only to merge several label PDFs into one printable file (Shipments page and order bulk actions).

| Library | Version | Licence | Source |
| --- | --- | --- | --- |
| FPDI (`fpdi/`) | 2.6.10 | MIT, see `fpdi/LICENSE.txt` | https://github.com/Setasign/FPDI (packagist `setasign/fpdi`) |
| FPDF (`fpdf/`) | 1.9.0 | Permissive, see `fpdf/license.txt` | http://www.fpdf.org (packagist `setasign/fpdf`) |

Only `fpdf.php` is included from FPDF; fonts are not needed for importing pages.
Both are loaded on demand and skipped when another plugin has already loaded them.
