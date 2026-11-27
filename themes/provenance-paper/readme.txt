=== Provenance Paper ===
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 8.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Block theme for sites that publish signed provenance records. Companion to the CMS Provenance plugin.

== Description ==

Paper, ink and a rust accent, set in Fraunces, Inter Tight and JetBrains Mono. Every page and post shows a record panel (stamp, record excerpt, facts or sources) that is filled from the page's own JSON-LD record, so it never claims more than the record says. Every template has exactly one <main>, the content root the plugin signs; the panel, comments and footer sit outside it.

The header navigation uses the menu with the slug "primary" when one exists.

Translations: German (languages/de_DE.po). Without a site icon, the theme serves assets/favicon.svg.

== Copyright ==

Provenance Paper, Copyright 2026 the CMS Provenance contributors.
Distributed under the terms of the GNU GPL, version 2 or later.

== Resources ==

Fraunces
Copyright 2018 The Fraunces Project Authors (https://github.com/undercasetype/Fraunces)
License: SIL Open Font License 1.1, assets/fonts/OFL-fraunces.txt
Files: assets/fonts/fraunces.woff2, assets/fonts/fraunces-italic.woff2 (Latin subset, variable)

Inter Tight
Copyright 2022 The Inter Project Authors (https://github.com/rsms/inter-tight)
License: SIL Open Font License 1.1, assets/fonts/OFL-intertight.txt
Files: assets/fonts/inter-tight.woff2 (Latin subset, variable)

JetBrains Mono
Copyright 2020 The JetBrains Mono Project Authors (https://github.com/JetBrains/JetBrainsMono)
License: SIL Open Font License 1.1, assets/fonts/OFL-jetbrainsmono.txt
Files: assets/fonts/jetbrains-mono.woff2 (Latin subset, variable)

The fonts are served from the theme. No request goes to a font CDN.
