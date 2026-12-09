# Development integration

Policy 4 requires PHP 8.5.13+ and the Componenta dependency lines declared in `composer.json`. CI resolves Config 4, DI 6 and the rest of the dependency graph from Packagist.

## Reproduce the integration

Use PHP 8.5.13+ and Composer 2 from a fresh checkout.

```bash
composer validate --strict
composer update --no-interaction --prefer-dist
composer test
composer analyse
composer audit
```

The workflow tests PHP 8.5.13 and the current PHP 8.5 patch. Its lowest-dependency job runs `composer update --prefer-lowest --prefer-stable` with the same package manifest.

## Verification scope

The callback tests were introduced against the old public API and failed for the missing capability before implementation. They cover direct calls, native attribute construction, private static first-class callables declared through a shared trait used by two classes, repeated evaluations with current inputs, result validation, and exception boundaries. The full existing test suite remains the preservation control. PHPStan runs at the repository's established maximum level.

PHP 8.5 introduced the constant-expression syntax; [PHP 8.5.13](https://www.php.net/ChangeLog-8.php#8.5.13) fixes the required trait callable scope and visibility behavior. Native closure persistence is not part of this feature.

## Performance measurements

Install the development dependencies as described above, then run:

```bash
composer bench
# Focus on a single benchmark class:
php vendor/bin/phpbench run --filter=ContextBench --report=aggregate
```

The PHPBench suite separates context construction and export, policy evaluation, provider resolution, and end-to-end enforcement. Setup (actors, permissions, configured policies, factories and context fixtures) is outside the timed methods. The oversized shared-array test measures the bounded rejection path; it is not a normal request-size measurement.

Compare the same PHP version, dependency revisions, OPcache settings and machine. Use the aggregate report to inspect time, memory and variation. Do not introduce absolute CI timing thresholds or cache authorization decisions based on benchmark results; preserve behavior using the regression suite before accepting optimizations.


## Coverage and mutation testing

With Xdebug enabled, run:

```bash
XDEBUG_MODE=coverage composer test:coverage
XDEBUG_MODE=coverage composer test:mutation
```

The first command requires at least 95% line coverage. The second uses Pest's
native mutation testing and includes uncovered source classes; its target is
90% mutation score. No coverage exclusions or mutant suppressions are introduced.
The regular CI verification runs line coverage on PHP 8.5.13. Full mutation
analysis can also be selected in a manual workflow dispatch once the workflow
is present on the default branch. For a release push to main, the minimum
mutation score and Composer dependency security audit are mandatory on the
PHP 8.5.13 verification job; publication depends on successful verification
jobs. Ordinary verification does not duplicate the expensive mutation run.
Neither a configured threshold nor a workflow declaration proves the measured
result: check the actual test and mutation reports before release.
