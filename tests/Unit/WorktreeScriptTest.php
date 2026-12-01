<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Runs scripts/worktree.sh and scripts/worktree-remove.sh in a scratch git repo. A fake `php` on
// PATH stands in for the PDO step (scripts/worktree-db.php): it keeps the databases in a file. The
// exit-code test runs the real worktree-db.php against the test Postgres.
class WorktreeScriptTest extends TestCase
{
    private const FAKE_PHP = <<<'SH'
        #!/bin/sh
        # $1 is scripts/worktree-db.php, $2 the command, $3 the database.
        echo "$2${3:+ $3}" >>"$FAKE_PG/calls"
        if [ -e "$FAKE_PG/down" ]; then echo "worktree-db: cannot connect to Postgres" >&2; exit 3; fi
        if [ -e "$FAKE_PG/login" ]; then echo 'worktree-db: cannot connect to Postgres: FATAL:  password authentication failed for user "pixelforge"' >&2; exit 1; fi
        if [ -e "$FAKE_PG/fail-$2-$3" ]; then echo "worktree-db: $2 $3: permission denied" >&2; exit 1; fi
        case "$2" in
          list)
            [ ! -e "$FAKE_PG/term-on-list" ] || kill -TERM "$(cat "$FAKE_PG/pid")"
            cat "$FAKE_PG/dbs" ;;
          create)
            if grep -qx "$3" "$FAKE_PG/dbs"; then echo exists; else echo "$3" >>"$FAKE_PG/dbs"; echo created; fi ;;
          drop)
            grep -vx "$3" "$FAKE_PG/dbs" >"$FAKE_PG/dbs.tmp" || true
            mv "$FAKE_PG/dbs.tmp" "$FAKE_PG/dbs" ;;
        esac
        SH;

    private string $tmp;

    private string $repo;

    private string $pg;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/worktree-test-'.bin2hex(random_bytes(6));
        $this->repo = "{$this->tmp}/repo";
        $this->pg = "{$this->tmp}/pg";
        $root = dirname(__DIR__, 2);

        mkdir("{$this->repo}/scripts", 0777, true);
        mkdir($this->pg);
        mkdir("{$this->tmp}/bin");
        foreach (['worktree.sh', 'worktree-remove.sh', 'worktree-lib.sh'] as $script) {
            copy("{$root}/scripts/{$script}", "{$this->repo}/scripts/{$script}");
            // Keep the mode of the checkout: the scripts run as the Makefile runs them, by their path.
            chmod("{$this->repo}/scripts/{$script}", fileperms("{$root}/scripts/{$script}") & 0777);
        }
        copy("{$root}/.env.example", "{$this->repo}/.env.example");
        file_put_contents("{$this->repo}/.gitignore", ".worktrees/\n.env\n");
        file_put_contents("{$this->tmp}/bin/php", self::FAKE_PHP);
        chmod("{$this->tmp}/bin/php", 0755);
        $this->setDatabases(['pixelforge', 'pixelforge_testing']);

        $this->git('init', '--quiet', '-b', 'main');
        $this->git('add', '.');
        $this->git('commit', '--quiet', '-m', 'init');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tmp);

        parent::tearDown();
    }

    public function test_it_creates_the_databases_and_writes_them_to_env(): void
    {
        $process = $this->worktree('Feat-X.1');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("WORKTREE={$this->repo}/.worktrees/Feat-X.1", $process->getOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_feat_x_1', 'pixelforge_feat_x_1_test'], $this->databases());
        $this->assertSame($this->expectedEnv('pixelforge_feat_x_1'), $this->env('Feat-X.1'));
    }

    public function test_it_creates_the_worktree_and_env_and_warns_when_postgres_is_unreachable(): void
    {
        touch("{$this->pg}/down");

        $process = $this->worktree('a');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('warning: databases pixelforge_a and pixelforge_a_test were not created', $process->getErrorOutput());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/a");
        $this->assertSame($this->expectedEnv('pixelforge_a'), $this->env('a'));
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
    }

    public function test_a_postgres_error_that_is_not_a_connect_fails_and_removes_what_it_made(): void
    {
        touch("{$this->pg}/fail-create-pixelforge_a_test");

        $process = $this->worktree('a');

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('could not create database pixelforge_a_test', $process->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/a");
        $this->assertSame('', $this->git('branch', '--list', 'wt-a')->getOutput());
    }

    public function test_a_failed_login_fails_and_removes_what_it_made(): void
    {
        touch("{$this->pg}/login");

        $process = $this->worktree('a');

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('password authentication failed for user "pixelforge"', $process->getErrorOutput());
        $this->assertStringNotContainsString('warning', $process->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/a");
        $this->assertSame('', $this->git('branch', '--list', 'wt-a')->getOutput());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->worktree('a');
        file_put_contents("{$this->repo}/.worktrees/a/.env", "DB_DATABASE=mine\n");
        $calls = file_get_contents("{$this->pg}/calls");
        $this->setDatabases(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test', 'pixelforge_gone']);

        $process = $this->worktree('a');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($calls, file_get_contents("{$this->pg}/calls"));
        $this->assertSame("DB_DATABASE=mine\n", $this->env('a'));
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test', 'pixelforge_gone'], $this->databases());
    }

    public function test_it_drops_the_databases_of_worktrees_that_are_gone(): void
    {
        $this->git('worktree', 'add', '--quiet', '-b', 'keep', '.worktrees/Keep.Me');
        $this->git('worktree', 'add', '--quiet', '-b', 'gone', '.worktrees/gone');
        (new Filesystem)->deleteDirectory("{$this->repo}/.worktrees/gone");
        mkdir("{$this->repo}/.worktrees/not-a-worktree");
        $this->setDatabases([
            'pixelforge', 'pixelforge_testing', 'pixelforge_gone', 'pixelforge_gone_test',
            'pixelforge_keep_me', 'pixelforge_keep_me_test', 'pixelforge_not_a_worktree',
        ]);

        $process = $this->worktree('new');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'pixelforge', 'pixelforge_testing', 'pixelforge_keep_me', 'pixelforge_keep_me_test',
            'pixelforge_new', 'pixelforge_new_test',
        ], $this->databases());
        $this->assertStringContainsString('dropped pixelforge_gone,', $process->getErrorOutput());
    }

    public function test_the_sweep_keeps_the_databases_of_a_worktree_whose_name_has_a_slash(): void
    {
        $this->assertSame(0, $this->worktree('feat/x')->getExitCode());

        $process = $this->worktree('b');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'pixelforge', 'pixelforge_testing', 'pixelforge_feat_x', 'pixelforge_feat_x_test',
            'pixelforge_b', 'pixelforge_b_test',
        ], $this->databases());
    }

    public function test_it_refuses_a_worktree_inside_another_or_around_another(): void
    {
        $this->assertSame(0, $this->worktree('feat')->getExitCode());
        $this->assertSame(0, $this->worktree('fix/a')->getExitCode());

        $inside = $this->worktree('feat/y');
        $around = $this->worktree('fix');

        $this->assertSame(1, $inside->getExitCode());
        $this->assertStringContainsString('NAME=feat/y nests with .worktrees/feat', $inside->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/feat/y");
        $this->assertSame(1, $around->getExitCode());
        $this->assertStringContainsString('NAME=fix nests with .worktrees/fix/a', $around->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_feat', 'pixelforge_feat_test', 'pixelforge_fix_a', 'pixelforge_fix_a_test'], $this->databases());
    }

    public function test_it_refuses_a_name_that_is_not_a_plain_relative_path(): void
    {
        foreach (['x/', 'a//b', '../out', './a', 'a/.', '/abs'] as $name) {
            $process = $this->worktree($name);

            $this->assertSame(1, $process->getExitCode(), $name);
            $this->assertStringContainsString("NAME={$name} is not a plain relative path", $process->getErrorOutput());
            $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases(), $name);
        }
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees");
        $this->assertDirectoryDoesNotExist("{$this->tmp}/out");
        $this->assertStringNotContainsString('wt-', $this->git('branch', '--list')->getOutput());
    }

    public function test_remove_refuses_a_name_that_is_not_a_plain_relative_path(): void
    {
        $this->worktree('x');

        foreach (['x/', 'a//b', '../repo/.worktrees/x', './x'] as $name) {
            $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => $name]);

            $this->assertSame(1, $process->getExitCode(), $name);
            $this->assertStringContainsString("NAME={$name} is not a plain relative path", $process->getErrorOutput());
        }
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_x', 'pixelforge_x_test'], $this->databases());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/x");
    }

    public function test_sigterm_after_the_databases_drops_those_it_created(): void
    {
        $this->setDatabases(['pixelforge', 'pixelforge_testing', 'pixelforge_t_test']);
        touch("{$this->pg}/term-on-list");

        $process = $this->worktree('t');

        $this->assertSame(143, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_t_test'], $this->databases());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/t");
        $this->assertSame('', $this->git('branch', '--list', 'wt-t')->getOutput());
    }

    public function test_a_name_over_the_postgres_limit_is_cut_and_hashed(): void
    {
        $long = str_repeat('a', 60);

        $this->assertSame(0, $this->worktree($long)->getExitCode());
        $this->assertSame(0, $this->worktree($long.'b')->getExitCode());

        [, , $first, $firstTest, $second, $secondTest] = $this->databases();
        $this->assertMatchesRegularExpression('/^pixelforge_a{38}_[0-9a-f]{8}$/', $first);
        $this->assertMatchesRegularExpression('/^pixelforge_a{38}_[0-9a-f]{8}$/', $second);
        $this->assertNotSame($first, $second);
        $this->assertSame("{$first}_test", $firstTest);
        $this->assertSame("{$second}_test", $secondTest);
        $this->assertSame(63, strlen($firstTest));
        $this->assertSame($this->expectedEnv($first), $this->env($long));
    }

    public function test_it_refuses_a_name_whose_databases_clash(): void
    {
        $this->assertSame(0, $this->worktree('x')->getExitCode());

        $testing = $this->worktree('Testing');
        $clash = $this->worktree('x_test');

        $this->assertSame(1, $testing->getExitCode());
        $this->assertStringContainsString('would use pixelforge_testing', $testing->getErrorOutput());
        $this->assertSame(1, $clash->getExitCode());
        $this->assertStringContainsString('clash with those of .worktrees/x', $clash->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/Testing");
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/x_test");
    }

    public function test_remove_drops_the_databases_then_the_worktree(): void
    {
        $this->worktree('a');
        $this->worktree('b');

        $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_b', 'pixelforge_b_test'], $this->databases());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/a");
        $this->assertStringNotContainsString('.worktrees/a', $this->git('worktree', 'list')->getOutput());
    }

    public function test_remove_removes_the_worktree_and_warns_when_postgres_is_unreachable(): void
    {
        $this->worktree('a');
        touch("{$this->pg}/down");

        $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('warning: databases pixelforge_a and pixelforge_a_test were not dropped', $process->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/a");
    }

    public function test_remove_keeps_the_worktree_on_a_postgres_error_that_is_not_a_connect(): void
    {
        $this->worktree('a');
        touch("{$this->pg}/fail-drop-pixelforge_a");

        $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('could not drop database pixelforge_a', $process->getErrorOutput());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/a");
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test'], $this->databases());
    }

    public function test_remove_keeps_the_worktree_on_a_failed_login(): void
    {
        $this->worktree('a');
        touch("{$this->pg}/login");

        $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('password authentication failed for user "pixelforge"', $process->getErrorOutput());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/a");
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test'], $this->databases());
    }

    public function test_remove_keeps_a_worktree_with_uncommitted_changes_and_its_databases(): void
    {
        $this->worktree('a');
        file_put_contents("{$this->repo}/.worktrees/a/new.txt", 'work');

        $process = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('uncommitted changes', $process->getErrorOutput());
        $this->assertFileExists("{$this->repo}/.worktrees/a/new.txt");
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test'], $this->databases());
    }

    public function test_run_from_inside_a_worktree_it_works_on_the_primary_checkout(): void
    {
        $this->worktree('b');

        $process = $this->worktree('c', "{$this->repo}/.worktrees/b/scripts");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("WORKTREE={$this->repo}/.worktrees/c\n", $process->getOutput());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/c");
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/b/.worktrees");
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_b', 'pixelforge_b_test', 'pixelforge_c', 'pixelforge_c_test'], $this->databases());
    }

    public function test_remove_run_from_inside_another_worktree_works_on_the_primary_checkout(): void
    {
        $this->worktree('b');
        $this->worktree('c');
        file_put_contents("{$this->repo}/.worktrees/b/new.txt", 'work');

        $dirty = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'b'], "{$this->repo}/.worktrees/c");
        unlink("{$this->repo}/.worktrees/b/new.txt");
        $clean = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'b'], "{$this->repo}/.worktrees/c");

        $this->assertSame(1, $dirty->getExitCode());
        $this->assertStringContainsString("{$this->repo}/.worktrees/b has uncommitted changes", $dirty->getErrorOutput());
        $this->assertSame(0, $clean->getExitCode(), $clean->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/b");
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_c', 'pixelforge_c_test'], $this->databases());
    }

    public function test_it_refuses_a_repo_whose_git_dir_is_not_its_dot_git(): void
    {
        $this->git('init', '--quiet', '--separate-git-dir', "{$this->tmp}/repo.git");

        $process = $this->worktree('a');
        $remove = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("the git dir {$this->tmp}/repo.git is not the .git of a checkout", $process->getErrorOutput());
        $this->assertSame(1, $remove->getExitCode(), $remove->getErrorOutput());
        $this->assertStringContainsString("the git dir {$this->tmp}/repo.git is not the .git of a checkout", $remove->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->tmp}/.worktrees");
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees");
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
    }

    public function test_the_scripts_run_by_their_path_as_the_makefile_runs_them(): void
    {
        $create = $this->worktree('a');
        $remove = $this->runScript('scripts/worktree-remove.sh', ['NAME' => 'a']);

        $this->assertSame(0, $create->getExitCode(), $create->getErrorOutput());
        $this->assertSame(0, $remove->getExitCode(), $remove->getErrorOutput());
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/a");
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
    }

    public function test_run_outside_a_git_repo_it_fails_on_git_and_not_on_the_git_dir(): void
    {
        mkdir("{$this->tmp}/elsewhere");
        $ceiling = ['GIT_CEILING_DIRECTORIES' => $this->tmp];

        $create = $this->runScript('scripts/worktree.sh', [...$ceiling, 'NAME' => 'a', 'BRANCH' => 'wt-a', 'BASE' => 'main'], "{$this->tmp}/elsewhere");
        $remove = $this->runScript('scripts/worktree-remove.sh', [...$ceiling, 'NAME' => 'a'], "{$this->tmp}/elsewhere");

        foreach ([$create, $remove] as $process) {
            $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            $this->assertStringContainsString('not a git repository', $process->getErrorOutput());
            $this->assertStringNotContainsString('is not the .git of a checkout', $process->getErrorOutput());
        }
        $this->assertDirectoryDoesNotExist("{$this->tmp}/elsewhere/.worktrees");
        $this->assertSame(['pixelforge', 'pixelforge_testing'], $this->databases());
    }

    /** @return array<string, array{int}> */
    public static function gitListPasses(): array
    {
        return ['the clash check' => [0], 'the sweep' => [1]];
    }

    #[DataProvider('gitListPasses')]
    public function test_a_failing_git_worktree_list_fails_and_keeps_the_databases_of_other_worktrees(int $passes): void
    {
        $this->assertSame(0, $this->worktree('a')->getExitCode());
        // A fake git first on PATH: `worktree list` passes $passes times, then fails; the rest goes to git.
        $git = trim((new Process(['sh', '-c', 'command -v git']))->mustRun()->getOutput());
        file_put_contents("{$this->tmp}/bin/git", <<<SH
            #!/bin/sh
            prev=
            for arg; do
              if [ "\$prev \$arg" = 'worktree list' ]; then
                n=\$(cat "\$FAKE_PG/git-list" 2>/dev/null || echo 0)
                echo \$((n + 1)) >"\$FAKE_PG/git-list"
                if [ "\$n" -ge {$passes} ]; then echo 'fake git: worktree list failed' >&2; exit 1; fi
              fi
              prev=\$arg
            done
            exec '{$git}' "\$@"
            SH);
        chmod("{$this->tmp}/bin/git", 0755);

        $process = $this->worktree('b');

        $this->assertNotSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('fake git: worktree list failed', $process->getErrorOutput());
        $this->assertSame(['pixelforge', 'pixelforge_testing', 'pixelforge_a', 'pixelforge_a_test'], $this->databases());
        $this->assertDirectoryExists("{$this->repo}/.worktrees/a");
        $this->assertDirectoryDoesNotExist("{$this->repo}/.worktrees/b");
    }

    /**
     * The libpq message of a failed connect, as pdo_pgsql puts it after "SQLSTATE[08006] [7] ", in
     * the wording before libpq 14 and in that of 14 and later ("connection to server at ... failed:").
     *
     * @return array<string, array{string, bool}>
     */
    public static function connectFailures(): array
    {
        $at = 'connection to server at "127.0.0.1", port 5432 failed: ';
        $socket = 'connection to server on socket "/var/run/postgresql/.s.PGSQL.5432" failed: ';
        $refused = "Connection refused\n\tIs the server running on that host and accepting TCP/IP connections?";

        return [
            'wrong password, pre-14' => ['FATAL:  password authentication failed for user "pixelforge"', false],
            'wrong password, 14+' => [$at.'FATAL:  password authentication failed for user "pixelforge"', false],
            'no pg_hba.conf entry, pre-14' => ['FATAL:  no pg_hba.conf entry for host "10.0.0.2", user "pixelforge", database "postgres", no encryption', false],
            'no pg_hba.conf entry, 14+' => [$at.'FATAL:  no pg_hba.conf entry for host "10.0.0.2", user "pixelforge", database "postgres", no encryption', false],
            'no postgres database, pre-14' => ['FATAL:  database "postgres" does not exist', false],
            'no postgres database, 14+' => [$at.'FATAL:  database "postgres" does not exist', false],
            'too many connections, pre-14' => ['FATAL:  sorry, too many clients already', false],
            'too many connections, 14+' => [$at.'FATAL:  sorry, too many clients already', false],
            'no password, pre-14' => ["fe_sendauth: no password supplied\n", false],
            'no password, 14+' => [$at."fe_sendauth: no password supplied\n", false],
            'refused on ::1, then a FATAL on 127.0.0.1' => [
                'connection to server at "localhost" (::1), port 5432 failed: '.$refused."\n"
                .'connection to server at "localhost" (127.0.0.1), port 5432 failed: FATAL:  password authentication failed for user "pixelforge"',
                false,
            ],
            'refused on ::1, then no password on 127.0.0.1' => [
                'connection to server at "localhost" (::1), port 5432 failed: '.$refused."\n"
                .'connection to server at "localhost" (127.0.0.1), port 5432 failed: fe_sendauth: no password supplied',
                false,
            ],
            'refused, pre-14' => ["could not connect to server: Connection refused\n\tIs the server running on host \"127.0.0.1\" and accepting\n\tTCP/IP connections on port 5432?", true],
            'refused, 14+' => [$at.$refused, true],
            'refused on each address, 14+' => [
                'connection to server at "localhost" (::1), port 5432 failed: '.$refused."\n"
                .'connection to server at "localhost" (127.0.0.1), port 5432 failed: '.$refused,
                true,
            ],
            'unknown host, pre-14' => ['could not translate host name "postgres" to address: Name or service not known', true],
            'unknown host, 14+' => ['could not translate host name "postgres" to address: Temporary failure in name resolution', true],
            'timeout, pre-14' => ['timeout expired', true],
            'timeout, 14+' => [$at.'timeout expired', true],
            'no socket, pre-14' => ["could not connect to server: No such file or directory\n\tIs the server running locally and accepting\n\tconnections on Unix domain socket \"/var/run/postgresql/.s.PGSQL.5432\"?", true],
            'no socket, 14+' => [$socket."No such file or directory\n\tIs the server running locally and accepting connections on that socket?", true],
            'network unreachable, pre-14' => ["could not connect to server: Network is unreachable\n\tIs the server running on host \"10.0.0.1\" and accepting\n\tTCP/IP connections on port 5432?", true],
            'network unreachable, 14+' => ['connection to server at "10.0.0.1", port 5432 failed: Network is unreachable', true],
            'no route to host, pre-14' => ["could not connect to server: No route to host\n\tIs the server running on host \"10.0.0.1\" and accepting\n\tTCP/IP connections on port 5432?", true],
            'no route to host, 14+' => ['connection to server at "10.0.0.1", port 5432 failed: No route to host', true],
            'anything else, pre-14' => ['SSL error: certificate verify failed', false],
            'anything else, 14+' => [$at.'SSL error: certificate verify failed', false],
            'anything else, no libpq message' => ['invalid connection option "foo"', false],
        ];
    }

    #[DataProvider('connectFailures')]
    public function test_a_failed_connect_is_unreachable_only_when_no_server_answered(string $message, bool $unreachable): void
    {
        require_once dirname(__DIR__, 2).'/scripts/worktree-db.php';

        $this->assertSame($unreachable, worktree_db_unreachable('SQLSTATE[08006] [7] '.$message));
    }

    public function test_the_script_exits_1_on_a_failed_login_and_3_when_no_server_answered(): void
    {
        $script = dirname(__DIR__, 2).'/scripts/worktree-db.php';
        // An unknown role gets a FATAL from the test Postgres under any auth method.
        $login = new Process([PHP_BINARY, $script, 'list'], null, ['DB_USERNAME' => 'no_such_role_worktree_db']);
        $login->run();
        $refused = new Process([PHP_BINARY, $script, 'list'], null, ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);
        $refused->run();

        $this->assertSame(1, $login->getExitCode(), $login->getErrorOutput());
        $this->assertStringContainsString('FATAL', $login->getErrorOutput());
        $this->assertSame(3, $refused->getExitCode(), $refused->getErrorOutput());
        $this->assertStringContainsString('Connection refused', $refused->getErrorOutput());
    }

    private function worktree(string $name, ?string $cwd = null): Process
    {
        return $this->runScript('scripts/worktree.sh', [
            'NAME' => $name, 'BRANCH' => "wt-{$name}", 'BASE' => 'main', 'WORKTREE_SKIP_FETCH' => '1',
        ], $cwd);
    }

    /**
     * @param  array<string, string>  $env
     * @param  string|null  $cwd  where it runs: the primary checkout by default
     */
    private function runScript(string $script, array $env, ?string $cwd = null): Process
    {
        // The fake php sends SIGTERM to the pid in $FAKE_PG/pid; exec keeps that pid for the script.
        // exec "$0" runs the script by its path, as the Makefile does, so it needs its exec bit.
        $process = new Process(['sh', '-c', 'echo $$ >"$FAKE_PG/pid"; exec "$0"', "{$this->repo}/{$script}"], $cwd ?? $this->repo, [
            ...$env,
            'FAKE_PG' => $this->pg,
            'PATH' => "{$this->tmp}/bin:".getenv('PATH'),
        ]);
        $process->run();

        return $process;
    }

    private function git(string ...$args): Process
    {
        $process = new Process(['git', '-c', 'user.name=test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', ...$args], $this->repo);
        $process->mustRun();

        return $process;
    }

    /** @param list<string> $names */
    private function setDatabases(array $names): void
    {
        file_put_contents("{$this->pg}/dbs", implode('', array_map(fn ($name) => "{$name}\n", $names)));
    }

    /** @return list<string> */
    private function databases(): array
    {
        return array_values(array_filter(explode("\n", $this->read("{$this->pg}/dbs"))));
    }

    private function env(string $name): string
    {
        return $this->read("{$this->repo}/.worktrees/{$name}/.env");
    }

    // Fails the test on a file that is missing, instead of comparing against false.
    private function read(string $path): string
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            $this->fail("Cannot read {$path}.");
        }

        return $contents;
    }

    private function expectedEnv(string $db): string
    {
        return str_replace(
            ["DB_DATABASE=pixelforge\n", "DB_TEST_DATABASE=pixelforge_testing\n"],
            ["DB_DATABASE={$db}\n", "DB_TEST_DATABASE={$db}_test\n"],
            $this->read("{$this->repo}/.env.example"),
        );
    }
}
