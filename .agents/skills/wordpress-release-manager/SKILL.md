---
name: wordpress-release-manager
description: Plan, gate, deploy, verify, promote, and roll back hs-manacost WordPress releases across GitHub, isolated CI, hs-manacost.ru, hs-manacost.com, origin, Cloudflare, and Moscow/Novosibirsk proxies. Use for pull requests, CI verifications, production promotions, configuration releases, hotfixes, plugin/theme updates, and release readiness decisions.
---

# WordPress Release Manager

Promote only the exact commit proven by main Quality. Make release state understandable and rollback executable before production changes.

## Select the scope

Start with `hs-manacost-project` and the affected subsystem. Use `infrastructure` for pipeline changes, `production_launch` for rollout planning and `release_handoff` for a formal audit or SRE handoff. Read [release-gates.md](references/release-gates.md) for required checks and [rollback.md](references/rollback.md) before release. The permanent `test.hs-manacost.ru` site is retired. Verify user flows on disposable CI fixtures.

## Candidate and PR

1. Confirm the repository, base, current main, worktree status, overlapping PRs and active deployments. Record affected users, domains, data, cache, SEO, security and rollback targets. Keep changes with distinct rollbacks separate.
2. Use a short branch and the smallest reproducing test while iterating. One integrator assembles the candidate and runs `make check`, staged security validation and all applicable specialist gates once per candidate. Respect the shared Make queue. Include `make integration` and `make visual` when required.
3. Commit, push to a branch and open a PR only as authorized. Record the full head SHA and base. Verify the commit matches the tested tree. Run independent checks and required fresh-context reviews in parallel against that SHA. Start PR CI alongside review when push is authorized and all pre-push requirements are met. Track results through native watches.
4. Any head change, including a rebase or review fix, invalidates the old decision. The only exception is an update from main made by the release service that leaves the PR diff unchanged (see below). Recheck scope and repeat the gates and reviews on the new candidate. Re-evaluate the diff and affected checks when the base changes. Missing, stale, failed, cancelled or timed-out evidence blocks release.

## Merge and production

По постоянному разрешению владельца от 2026-12-21 в `AGENTS.md` один ответственный доводит обычное порученное изменение hs-manacost.ru через один PR и службу выпуска до автовыкладки и проверки production. Дожидайтесь завершения без повторных вопросов. Передавайте между агентами статус, SHA и результаты в доступных обсуждениях и worktree.

1. Перед допуском сверьте поручение с действующим разрешением и исключениями в `AGENTS.md`. Учитывайте отзыв, паузу и ограничения задачи. За пределами разрешения остановитесь до допуска или слияния, пока владелец явно не разрешит выпуск. Чужой PR, метка и успешный CI прав на выпуск не дают.
2. Re-read the PR immediately before acting. Require the expected repository and main target, current head equal to the reviewed SHA, independent review and all required approvals on that SHA, no blockers, and passing required checks including GitHub Actions `quality-ready`. The release service serializes competing integrations and deployments.
3. Merges go through the local release service, not the GitHub merge queue. Once authorized and reviewed, register the full reviewed SHA once (`release_queue.py approve`, see `docs/operations/ci-release.md`). It waits for `quality-ready`, a branch that contains the current main and the end of the previous release, then merges that exact head. If the service is unavailable or anyone else changes the head, stop. Never merge around the service, bypass branch protection, enable unattended merge on a moving head or push directly to main.
4. When main moves first, leave the approved branch to the service. It merges main into the next branch in line and compares the PR diff before and after. With the same changes the review and approval carry over to the new head and only CI runs again. A PR with failed checks or open objections is skipped until its author repairs it. After a conflict or a changed diff the approval lapses: resolve it, repeat checks and review and approve the new head. Pull the branch before pushing to it. `release_queue.py update NUMBER SHA` does the same by hand for a branch without an approval or with checks that failed because of an old main. It reports whether the review stands and never grants an approval. PR checks deploy nothing. After merge, identify the resulting main push SHA separately. Only the pipeline may reuse earlier checks.
5. Successful main push Quality triggers `Promote production` automatically for that exact SHA. Monitor the existing run, attempt and Reader package. Never promote PR artifacts or start a duplicate deployment. Confirm the recorded production SHA and verify `.ru`, `.com`, origin, Moscow and Novosibirsk. A queued or skipped run is no proof of deployment.
6. For an explicitly authorized rollback or hotfix follow `docs/operations/ci-release.md`. Set `MANACOST_AUTO_PROMOTE=false`, cancel pending promotions, wait for active runs and select a compatible main Quality SHA with a retained Reader artifact and matching installed helpers. A failed release or a rollback voids earlier approvals once another PR repairs main. Give them again; the reviews stand while the diff is unchanged. Verify production, approve the PR that repairs main with `--main-inspected`, then restore automatic promotion so that the service can merge it.

## Plugin/theme releases

- Update one regular plugin per change and produce a compatibility report.
- Newspaper/tagDiv and commercial plugins remain manual-only and require integration plus visual regression review.
- Never enable production auto-update for commercial plugins or Newspaper.
- Preserve active plugin inventory, licenses outside Git and a source/runtime rollback copy.

## Hard stops

- Never deploy a dirty tree, unreviewed runtime copy, failed CI commit or SHA different from the verified main commit.
- Never make production the first test environment.
- Never combine a risky data migration with an unrelated code release.
- Never bypass backup/restore gates for DB, media or destructive changes.
- Never promote when canonical/noindex, images, article body, editor, views, cache or any proxy differs from expected behavior.
- An emergency hotfix still requires explicit authority, narrow scope, rollback and immediate source backport.

## Completion evidence

Report PR and commit SHA, check URLs/results, CI verification and smoke evidence, exact production workflow run if authorized, affected cache/data/SEO/security, regional verification and rollback target. Explicitly state when production was not changed.
