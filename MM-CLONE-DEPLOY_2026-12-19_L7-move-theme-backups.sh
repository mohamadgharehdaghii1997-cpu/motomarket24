#!/bin/bash
# MM-CLONE-DEPLOY_2026-12-19 - L7: move old theme *.backup* copies out of the web root.
#
# For the Clone (or later production) only after the team decides to run it.
# - Default is a DRY RUN: it only reports. Add --apply to move.
# - A file is moved only if its SHA-256 equals the manifest below (the LF copy
#   in the repository). Anything else is reported and left where it is.
# - Nothing is ever deleted. Files go to <site>/archive/theme-backups/ (two
#   levels above the WordPress root, i.e. outside the web root on a Local site:
#   <site>/app/public -> <site>/archive). Use --dest to choose another folder.
# - Each moved file is hashed again after the move.
#
# Usage: bash MM-CLONE-DEPLOY_2026-12-19_L7-move-theme-backups.sh /path/to/app/public [--apply] [--dest DIR]
set -u
WP="${1:?WordPress root (app/public) required}"; shift
APPLY=0; DEST=""
while [ $# -gt 0 ]; do case "$1" in --apply) APPLY=1;; --dest) DEST="$2"; shift;; esac; shift; done
THEME="$WP/wp-content/themes/motomarket"
[ -d "$THEME" ] || { echo "theme folder not found: $THEME"; exit 1; }
[ -n "$DEST" ] || DEST="$(cd "$WP/../.." && pwd)/archive/theme-backups"
case "$(cd "$WP" && pwd)" in "$DEST"*) echo "destination inside the WordPress root, stop"; exit 1;; esac
echo "theme: $THEME"; echo "destination: $DEST"; [ $APPLY = 1 ] && echo "MODE: APPLY" || echo "MODE: DRY RUN"
moved=0; skipped=0; missing=0
while IFS=$'\t' read -r rel sum; do
  [ -z "$rel" ] && continue
  src="$THEME/$rel"
  if [ ! -f "$src" ]; then echo "MISSING  $rel"; missing=$((missing+1)); continue; fi
  now=$(sha256sum "$src" | cut -c1-64)
  if [ "$now" != "$sum" ]; then echo "SKIP (checksum differs) $rel"; skipped=$((skipped+1)); continue; fi
  if [ $APPLY = 1 ]; then
    mkdir -p "$(dirname "$DEST/$rel")"
    if [ -e "$DEST/$rel" ]; then echo "SKIP (already in destination) $rel"; skipped=$((skipped+1)); continue; fi
    mv "$src" "$DEST/$rel"
    after=$(sha256sum "$DEST/$rel" | cut -c1-64)
    [ "$after" = "$sum" ] && echo "MOVED    $rel" || echo "WARNING checksum after move differs: $rel"
  else
    echo "WOULD MOVE $rel"
  fi
  moved=$((moved+1))
done <<'MANIFEST'
assets/images/motomarket-hero-background.png.backup-before-new-hero	6c65673815b772ed6c64f36818c242ce234ee31826e284272e8a3f7561ccce57
assets/js/store-suggestions.js.backup-20261125-155301	0cf6daf75606f51bd05a70bf1de0c32fa0f9986317e3d70d27a6fcc01a4b60bf
assets/js/store-suggestions.js.backup-before-public-suggestions-20261125-170610	0ec7eb737db20b72f27a747488b2a21525852276c0559886cb1504b045a61393
assets/js/store-suggestions.js.backup-before-responsive-public-width-20261125-172052	b2efe7eb8cb8f6b9dc0bb1fb8e8ec04e54467b0f8aadd6559f14c7560af25e3c
front-page.html.backup-before-home-background	7ea9a8a310e6902c1aeeaf918a1fee4884732434552f961216f02045be2e5d89
functions.php.backup-20261125-155301	86aa79c046fd2944790123653d18ee5b6e94df158e41d1b35dd6fec69aa4b06a
functions.php.backup-before-benefit-links	fc7d5b352567e633746591752c491a76991e18f72cda73135fb9ee0668a9ac05
functions.php.backup-before-category-archive-fix-20261125-164646	8a40ba8fb783c7c5b7f3db4b653f5ac3804c8297395165b35fa6c7bc90861064
functions.php.backup-before-category-grid	e8b4d1879d23d5551f87897361936187b1f0e92d183ce9b0695a26af3ce6132f
functions.php.backup-before-global-suggestions-enqueue-20261125-170802	b11a55766be15d763e93fe2581ffc6cb6c06b456d3ad787c8427ef13b555943b
functions.php.backup-before-home-stores-code-20261125-162504	8a40ba8fb783c7c5b7f3db4b653f5ac3804c8297395165b35fa6c7bc90861064
functions.php.backup-before-home-stores-section	8a40ba8fb783c7c5b7f3db4b653f5ac3804c8297395165b35fa6c7bc90861064
functions.php.backup-before-live-suggestions-fix-20261125-153934	6fc85c2e7d5fc008e04581c7141cad217a62000676d5ab4acd18746bd8aa915c
functions.php.backup-before-public-category-search-20261125-165526	330535afa4263a1c60d0326cf98d5b97f9375da05b84009ce643fbd1cf2fcde3
functions.php.backup-before-public-live-suggestions-20261125-170306	f709de2c09e2af7aee7cb18308316295f2a70c9403f6aeccaf152585e25a2edb
functions.php.backup-before-public-suggestions-form-20261125-170411	5c9c8513ed521b82f9d7bc3678e1b94abc14fd1ec5e4ef5d92dd1a5fa5804a6f
functions.php.backup-before-rollback-20261125-163116	94d6a1f9003af317698aa7e3f8f4158a2914e6ec758167a0a34fcf8c43fe0137
functions.php.backup-before-store-archive	f421b69849bd4c553f0f99766b8601a7f0bb657fa0e271a8144f717d7e6eaac9
functions.php.backup-before-store-column-fix	dcc70fd78b92913daa06a265978a6d8e307afde1b4f6a69d5bc65ffd28aaf287
functions.php.backup-before-store-connection	3bc25b32bc71f696e933948ea963bff1fe3040c5a8561de111757ecc9a417a2a
functions.php.backup-before-store-cpt	dcc70fd78b92913daa06a265978a6d8e307afde1b4f6a69d5bc65ffd28aaf287
functions.php.backup-before-store-cpt-id-fix	68eb1fcc5cfe505fae94aba2c37fcbf1cfc0fcb12fa28a169846e329851a7b46
functions.php.backup-before-store-search-redesign	8cf3f68d533c096bc79d98311d083c7fbfa56a701b99b0e4c89b747c64bb34d6
functions.php.backup-before-store-system	0ac4d19b45ab6cfc24f3746d73e83e3ee9883747f0ce084c2d925be8928837e5
parts/footer.html.backup-before-graphite	cf7cd5bd4fe20b9c777b1769e8c057d16bc5dbf27c9ba02c44e8bf4f5fdada8a
parts/header.html.backup-before-remove-header-search	36ba98d333b95b7f3c88862155eba776f9813d98a41ca5c886bb7bc76010915e
style.css.backup-20261125-155301	636daaa0f562bb50a3f134203d9abdfae95a6817c8c8d8cc6cc1443814d74afa
style.css.backup-before-benefit-links	d021765bc481884c9e27c2d7eddbfc7885b7fa56e1d9a434f367dd55c506923e
style.css.backup-before-benefits-section	d80588b19b478c9f6d74aa651cbd96e1cf5bd937b8ea71cfe5fb267167f3b4bf
style.css.backup-before-category-grid	337e4ecc3df15b6f1a6197c359de56fddff83b0525fa76277efbc272f24abb3a
style.css.backup-before-dropdown-semicolon-fix	bfbb5f19b3add6ff81dd617a122e37fd805ddfc671dea0edeb425d006f686c96
style.css.backup-before-hero	9c3e43aa77177c26ac0c43bad6af8542a57b1dfe22757a9bd81916a691e1f150
style.css.backup-before-hero-fix	8a8c6c595d5518c1bc97bd041c5b70ba722e713f7c834cb32af435816dc9f94e
style.css.backup-before-home-background	32d6abb0b3e06504ecf63f7f3c83a2d9e3f7419ed0187e7e4d76fe1d432035f1
style.css.backup-before-home-search	f9a16b89ebf134e19696ff47012125d3dc1448183d8ed274fea84741f1882138
style.css.backup-before-home-stores-design-20261125-162820	ff1dab9fe73d9c389a1357abbb05ef7e1da2b4d3ec025787de9f1e0beda0ee54
style.css.backup-before-home-stores-section	ff1dab9fe73d9c389a1357abbb05ef7e1da2b4d3ec025787de9f1e0beda0ee54
style.css.backup-before-premium-gloss-20261124	32d6abb0b3e06504ecf63f7f3c83a2d9e3f7419ed0187e7e4d76fe1d432035f1
style.css.backup-before-public-suggestions-style-20261125-171238	ff1dab9fe73d9c389a1357abbb05ef7e1da2b4d3ec025787de9f1e0beda0ee54
style.css.backup-before-rollback-20261125-163116	baac75ffa6c1d068340eda82e2a0c22afe79fa39f10ae831ce5f1f0583353bd8
style.css.backup-before-store-page	d12c1c33f608f69f4be313ace03aadf15111780fabeab6850a5f629faf55fed8
style.css.backup-before-store-search-redesign	482ee8be476f64715807343501a0217aa419a9d3dbfd7ef7accf269223c9df8b
style.css.backup-before-suggestion-position-fix	ed00a9d94658a1f45dcd7a11df14e7f62f262d9ac141c1c322a771d0b4337603
templates/archive-product.html.backup-before-category-design	693b1d52d1f986108b930b58151df6ee4f801954643563f3eccb6a1f0de3a838
templates/archive-product.html.backup-before-category-grid	693b1d52d1f986108b930b58151df6ee4f801954643563f3eccb6a1f0de3a838
templates/archive-product.html.backup-before-public-category-search-20261125-165625	1900240e8830249a92876032f90dd4d628177d3ff244dab84eb1924c7fa598ff
templates/front-page.html.backup-before-benefit-links	42a607b17b2ba5dd394d8eb2bd647bbac108919c45ced62e2954fa5d29415c95
templates/front-page.html.backup-before-benefits-section	a31ff55ccf64018019c55a547e7a68441f031e175917fda06da581bc9d99a9d4
templates/front-page.html.backup-before-hero	e6dc8d0378a39760f0352c8a4cc725c2055133dde83bd5d317b7f29394fd2dcc
templates/front-page.html.backup-before-hero-fix	4bfae34a4c6169a30c4655e834139fbc1d9ae24363d7f1a12428e6226df852cd
templates/front-page.html.backup-before-hero-stores-link-20261125-163453	7ea9a8a310e6902c1aeeaf918a1fee4884732434552f961216f02045be2e5d89
templates/front-page.html.backup-before-home-search	41631e0969d9164a44025ab06317e1c2c75e7b1028fa74f83b13ca8cb3431f01
templates/front-page.html.backup-before-home-shortcode-block-fix-20261125-170525	561acbce8ad88b69ded1e8bab9ef808fc63e9e208e48dd7f1ba839e214d6b486
templates/front-page.html.backup-before-home-stores-section	7ea9a8a310e6902c1aeeaf918a1fee4884732434552f961216f02045be2e5d89
templates/front-page.html.backup-before-inserting-home-stores-20261125-162627	7ea9a8a310e6902c1aeeaf918a1fee4884732434552f961216f02045be2e5d89
templates/front-page.html.backup-before-public-suggestions-form-20261125-170411	54c8ed4aec4c2a9a2cfdf5b1f92d8f1f0d2e800e918e2c6aa90054ac95d10a31
templates/front-page.html.backup-before-remove-home-categories	cf08416b59ce0fc39b9eac15af8d7fcd347b1a62e1579cb42257ca232e61eb7c
templates/front-page.html.backup-before-remove-latest-products	68755edf9a2468b5fc7a862f22a1e84f389532512f8dc2fbb52b00d36844a7e9
templates/front-page.html.backup-before-rollback-20261125-163116	88ad017531e899fc795c2114ea6606e0048be02b00000ae88b86023550d13871
theme.json.backup-before-champagne-silver	3caedd61d48da95655504cca7463f4d39e5bdaab16df2485e781be629dbb694f
theme.json.backup-before-estedad	f118a9b2bf9b23d44e1198d4093739ef879f70127e12eced11792b1392546bc8
theme.json.backup-before-silver-background	1ce59f6de407d3db3bd0e8324eefc7a267c239d156ec606ed8a5c6792d3a09d9
MANIFEST
echo "matched: $moved  skipped: $skipped  missing: $missing  (expected 62 matched on an unchanged Clone theme)"
