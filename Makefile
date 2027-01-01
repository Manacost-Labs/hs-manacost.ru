# Shared slots for preflight and other work. Each checkout runs one gate at a time.
# GitHub Actions already isolates jobs. Keep its original recipes and parallelism.
heavy_goals := check test reader-test articles-mcp-test code-quality quality-extended quality-unit quality-rector quality-deptrac quality-changed quality-phpstan quality-mutation integration visual admin-performance php-lint web-v2-check web-v2-browser-test reader-browser-test image-frame-browser-test lightbox-browser-test
local_goals := $(or $(MAKECMDGOALS),check)
ifeq ($(GITHUB_ACTIONS)$(HS_LOCAL_SLOT),)
ifeq ($(local_goals),integration)
# Each line runs and tears down a complete disposable stack. Let other
# worktrees enter the same lock before starting the next stack.
integration: private SHELL := /usr/bin/env
integration: private .SHELLFLAGS := python3 ops/code-quality/local-queue.py /bin/sh -c
else ifneq ($(filter $(heavy_goals),$(local_goals)),)
queue_local := 1
endif
endif

ifeq ($(queue_local),1)
.DEFAULT_GOAL := check
.PHONY: $(local_goals)
.NOTPARALLEL:
$(local_goals): export HS_LOCAL_GOAL = $@
check: export HS_LOCAL_FOCUSED := $(if $(CI),,1)
ifeq ($(local_goals),check code-quality)
# Run both gates in order without losing our turn after the first one.
code-quality: check
check:
	@python3 ops/code-quality/local-queue.py $(MAKE_COMMAND) --jobs=3 --output-sync=target HS_LOCAL_SLOT=1 check \
		--then $(MAKE_COMMAND) HS_LOCAL_SLOT=1 HS_LOCAL_GOAL=code-quality code-quality
else
$(local_goals):
	@python3 ops/code-quality/local-queue.py $(MAKE_COMMAND) $(if $(filter check,$@),--jobs=3 --output-sync=target) HS_LOCAL_SLOT=1 "$$HS_LOCAL_GOAL"
endif
else
.PHONY: check composer-validate code-quality php-lint test lightbox-test lightbox-browser-test image-frame-test image-frame-browser-test reader-test reader-browser-test reader-css-check web-v2-check web-v2-browser-test shell-check skill-audit contracts contract-check change-impact integration visual admin-performance plugin-audit

.PHONY: nginx-media-test seo-regression-test

check: test web-v2-check php-lint articles-mcp-test composer-validate quality-config contract-check skill-audit lightbox-js image-frame-js reader-css-check reader-test shell-check nginx-media-test

.PHONY: quick
quick:
	@python3 ops/ci/quick-check.py

seo-regression-test:
	@python3 -m unittest tests.test_seo_regression_suite tests.test_seo_recovery_20261214 -v

.PHONY: quality-config quality-plan quality-verify design-verify quality-retrieval-eval quality-cache-stats quality-pilot-report quality-usage-report
quality-config:
	@python3 ops/code-quality/quality-guard.py --check-config

quality-plan:
	@python3 ops/code-quality/quality-guard.py --plan

quality-verify:
	@python3 ops/code-quality/quality-guard.py

design-verify:
	@python3 ops/code-quality/quality-guard.py --family design --task-type ui

quality-retrieval-eval:
	@context-economy --project . retrieval-eval --manifest config/retrieval-eval.json

quality-cache-stats:
	@context-economy --project . cache-stats

quality-pilot-report:
	@context-economy --project . pilot-report

quality-usage-report:
	@context-economy --project . report --end-to-end

nginx-media-test:
	@python3 ops/nginx/tests/check_media_negotiation.py
	@python3 ops/nginx/media-negotiation/test_deploy.py
	@python3 ops/nginx/media-negotiation/test_tls.py

composer-validate:
	@composer validate --strict --no-check-publish

# Independent of each other: CI runs them side by side, a local gate in order.
code-quality: composer-validate quality-extended quality-changed quality-phpstan

.PHONY: quality-extended quality-unit quality-rector quality-deptrac quality-changed quality-phpstan quality-mutation quality-audit quality-wpscan quality-query-monitor quality-advisories
quality-extended: quality-unit quality-rector quality-deptrac

quality-unit:
	@vendor/bin/phpunit -c config/phpunit.xml

quality-rector:
	@python3 ops/code-quality/rector-ratchet.py

quality-deptrac:
	@mkdir -p .artifacts
	@vendor/bin/deptrac analyse --config-file=config/deptrac-quality.yaml --cache-file=.artifacts/deptrac.cache --no-progress

quality-changed:
	@ops/code-quality/run.sh changed
	@cd tests && python3 -B -m unittest test_project_architecture.ArchitectureTests.check_installed_analyzers

quality-phpstan:
	@ops/code-quality/run.sh full

quality-mutation:
	@ops/code-quality/mutation.sh

quality-audit:
	@composer audit --locked

quality-advisories:
	@ops/integration/diagnostics.sh --advisories

quality-wpscan:
	@ops/integration/diagnostics.sh --wpscan

quality-query-monitor:
	@ops/integration/diagnostics.sh --query-monitor

# These processes start outside the make jobserver. Cap them when sharing the local slot.
lint_workers := $(if $(filter check,$(HS_LOCAL_GOAL)),4,"$$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 4)")
# CI passes PHP_LINT_BASE for a pull request whose base was linted in full.
lint_files = $(if $(PHP_LINT_BASE),git diff --no-renames --diff-filter=d --name-only -z '$(PHP_LINT_BASE)^{commit}' HEAD -- 'wordpress/*.php' 'config/*.php',find wordpress config -type f -name '*.php' -print0)
# A pipe would hide a failed search, and then there is nothing to check.
php-lint:
	@mkdir -p .artifacts
	@$(lint_files) >.artifacts/php-files
	@python3 ops/code-quality/php-lint.py --jobs $(lint_workers) <.artifacts/php-files

test:
	@python3 ops/ci/run-tests.py

# The MCP OAuth round trip imports Reader's HTTP server. A fresh checkout needs
# its locked dependencies even when running just the article tests.
articles-mcp-test reader-test: | services/reader/node_modules/.package-lock.json
services/reader/node_modules/.package-lock.json: services/reader/package-lock.json services/reader/package.json
	@npm ci --prefix services/reader --ignore-scripts --no-fund

reader-test:
	@for source in services/reader/*.js; do node --check "$$source" || exit; done
	@node --test services/reader/test/*.test.js
	@for source in wordpress/mu-plugins/hs-manacost-reader/*.js; do node --check "$$source" || exit; done
	@python3 -m unittest discover -s tests/reader-ui -v

# Discovery in "test" already covers both Python modules.
.PHONY: lightbox-js image-frame-js
lightbox-js:
	@node --check wordpress/mu-plugins/hs-manacost-lightbox/lightbox.js

lightbox-test: lightbox-js
	@python3 -m unittest tests.test_content_lightbox -v

lightbox-browser-test: tests/lightbox/browser.mjs

image-frame-js:
	@node --check wordpress/mu-plugins/hs-article-image-frame/frame.js

image-frame-test: image-frame-js
	@python3 -m unittest tests.test_article_image_frame -v

image-frame-browser-test:
	@mkdir -p .artifacts/image-frame
	@node tests/image-frame/browser.mjs

reader-css-check:
	@tmp_file=$$(mktemp); trap 'rm -f "$$tmp_file"' EXIT; \
		./node_modules/.bin/tailwindcss -c tailwind.config.js \
		-i wordpress/mu-plugins/hs-manacost-reader/tailwind.input.css \
		-o "$$tmp_file" --minify >/dev/null; \
		cmp -s "$$tmp_file" wordpress/mu-plugins/hs-manacost-reader/tailwind.css || \
		{ echo "Reader Tailwind CSS is stale; run npm run build:reader-css" >&2; exit 1; }

# Each script owns its server, port and browser. They take turns here, CI adds --jobs. Longest first.
reader_browser_tests := $(addprefix tests/,reader-ui/browser.mjs lightbox/browser.mjs reader-ui/comments-flows.mjs \
	reader-ui/comments-browser.mjs cover-intent/browser.mjs reader-ui/community-browser.mjs support/first-paint-check.mjs \
	support/fixture-network.mjs prerender-guards/browser.mjs reader-ui/mcp-oauth-browser.mjs \
	reader-ui/favorite-cover-browser.mjs reader-ui/header-session-browser.mjs reader-ui/profile-page.mjs reader-ui/article-reactions.mjs \
	reader-ui/analytics-browser.mjs)
.PHONY: $(reader_browser_tests)
# The lightbox script judges single animation frames, so in a parallel run its neighbours yield the processor to it.
$(reader_browser_tests):
	@$(if $(filter-out tests/lightbox/browser.mjs,$@),$(yield)) node $@

reader-browser-test: $(reader_browser_tests)

web-v2-check:
	@npm ci --prefix services/web-v2 --ignore-scripts
	@python3 -B ops/ci/npm-audit.py services/web-v2
	@npm run lint --prefix services/web-v2
	@npm run typecheck --prefix services/web-v2
	@npm run test --prefix services/web-v2
	@npm run build --prefix services/web-v2

web-v2-browser-test: web-v2-check
	@npm run test:browser --prefix services/web-v2

shell-check:
	@find ops -type f -name '*.sh' -print0 | xargs -0 -n 1 bash -n
	@bash -n ops/deploy.sh ops/smoke-check.sh ops/sync-ai-skills.sh ops/ci/hs-manacost-ci-deploy
	@if command -v shellcheck >/dev/null 2>&1; then find ops -type f -name '*.sh' -print0 | xargs -0 shellcheck && shellcheck ops/deploy.sh ops/smoke-check.sh ops/sync-ai-skills.sh ops/ci/hs-manacost-ci-deploy; fi
	@if command -v actionlint >/dev/null 2>&1; then actionlint .github/workflows/*.yml; fi
	@echo "Shell syntax: OK"

skill-audit:
	@python3 ops/ai-skills/audit.py

contracts:
	@python3 ops/contracts/scan-wordpress-contracts.py --write

contract-check:
	@python3 ops/contracts/scan-wordpress-contracts.py --check

change-impact:
	@.agents/skills/wordpress-change-impact/scripts/analyze_change_impact.py --base "$${CHANGE_IMPACT_BASE:-origin/main}" --format markdown

integration:
	@ops/integration/run.sh
	@ops/integration/api-gallery.sh
	@bash ops/integration/article-cards.sh
	@bash ops/integration/card-changes.sh
	@bash ops/integration/ad-slots.sh
	@bash ops/integration/bg-games.sh
	@bash ops/integration/bg-video.sh
	@bash ops/integration/bg-timewarp.sh
	@bash ops/integration/fun-decks.sh
	@bash ops/integration/streamers.sh
	@bash ops/integration/cosmetics.sh
	@bash ops/integration/leaderboards.sh
	@bash ops/integration/new-home.sh
	@bash ops/integration/assemble.sh
	@bash ops/integration/bg-heroes.sh
	@bash ops/integration/card-library.sh
	@bash ops/integration/archetypes.sh
	@bash ops/integration/meta.sh
	@bash ops/integration/matchups.sh
	@bash ops/integration/arena-legendaries.sh
	@bash ops/integration/arena-class-tiers.sh
	@bash ops/integration/arena-card-tiers.sh
	@bash ops/integration/page-promos.sh
	@bash ops/integration/article-images.sh
	@bash ops/integration/shortcodes-gallery.sh
	@bash ops/integration/hs-roles.sh
	@bash ops/integration/hearthpulse-users.sh
	@bash ops/integration/image-frame.sh

visual:
	@RUN_VISUAL=1 ops/integration/run.sh

admin-performance:
	@RUN_PERFORMANCE=1 ops/integration/run.sh

plugin-audit:
	@python3 ops/plugins/audit-updates.py --output-dir .artifacts/plugin-audit

.PHONY: articles-mcp-test
articles-mcp-test:
	@npm ci --prefix services/articles-mcp --ignore-scripts --no-fund
	@python3 -B ops/ci/npm-audit.py services/articles-mcp
	@for source in services/articles-mcp/*.js; do node --check "$$source" || exit; done
	@npm test --prefix services/articles-mcp
	@node services/articles-mcp/smoke.js

endif
