# Release & Rollback Runbook (myshop_pipeline)

## Versioning Policy
- Tag format: `pipeline-YYYY.MM.DD-NN`
- Example: `pipeline-2026.02.26-01`
- Scope: Git repository at `modules/custom/myshop_pipeline`

## Release Steps
1. Verify clean worktree (`git status --short` must be empty).
2. Validate code (`php -l src/Commands/MyShopPipelineCommands.php`).
3. Rebuild Drupal cache (`drush cr`).
4. Update changelog entry for the release.
5. Commit release changes.
6. Create annotated tag.
7. Push commit + tag.
8. Save release proof (`git show --stat --oneline --no-patch <tag>`).

## Quick Rollback
1. Optional safety: set safe mode first:
   - `drush php:eval "\Drupal::state()->set('myshop_pipeline.safe_mode', TRUE);"`
2. Checkout target tag:
   - `git checkout <tag>`
3. Rebuild cache:
   - `drush cr`
4. Restart timers/services that call pipeline commands.
5. Verify commands and dry-run checks.
6. Disable safe mode after validation (if desired):
   - `drush php:eval "\Drupal::state()->set('myshop_pipeline.safe_mode', FALSE);"`

## Dry-run rollback probe
- Use script `scripts/pipeline_rollback.sh --tag <tag> --dry-run`
