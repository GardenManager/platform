#!/bin/sh
# Checks tools/check-conventions against throwaway repositories in var/test-ci; `make test-ci` runs it on the host.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
work="$root/var/test-ci/conventions"
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
indent() { sed 's/^/      /'; }

git_() { git -C "$work" -c user.name=Fixture -c user.email=fixture@example.invalid -c commit.gpgsign=false "$@"; }
commit() { git_ commit --quiet --allow-empty --message "$1"; }

# A repository with one commit on main and the branch checked out.
repository() {
    rm -rf "$work"
    mkdir -p "$work"
    git -C "$work" init --quiet --initial-branch=main
    commit 'chore: start (GM-1)'
    git_ switch --quiet --create "$1"
}

run() {
    output=$(cd "$work" && sh "$root/tools/check-conventions" main HEAD "$1" 2>&1)
    status=$?
}

expect_pass() {
    run "$2"
    if [ "$status" -eq 0 ]; then
        ok "$1"
    else
        fail "$1"
        printf '%s\n' "$output" | indent
    fi
}

# expect_fail <description> <branch> <text>...: the check fails and reports every text.
expect_fail() {
    description=$1
    branch=$2
    shift 2
    run "$branch"
    if [ "$status" -ne 1 ]; then
        fail "$description: exit status $status, not 1"
        printf '%s\n' "$output" | indent
        return
    fi
    for text in "$@"; do
        if ! printf '%s\n' "$output" | grep -qF -- "$text"; then
            fail "$description: does not report $text"
            printf '%s\n' "$output" | indent
            return
        fi
    done
    ok "$description"
}

check_branches() {
    echo '== Branch names'
    for branch in GM-54-review-loop GM-7-x GM-123-a1-b2; do
        repository "$branch"
        commit "feat: add a thing ($(printf '%s' "$branch" | sed 's/^\(GM-[0-9]*\)-.*/\1/'))"
        expect_pass "$branch is a story branch" "$branch"
    done
    for branch in feature/login gm-54-review GM-54 GM-54-Review GM-54-review- GM-x-review main; do
        repository GM-1-placeholder
        expect_fail "$branch is not a story branch" "$branch" "branch $branch is not GM-<n>-<slug>"
    done
}

check_subjects() {
    echo '== Commit subjects'
    repository GM-54-review-loop
    commit 'feat(identity): add tenant status machine (GM-54)'
    commit 'feat(platform-cqrs): add the query bus (GM-54)'
    commit 'fix: close the gaps the review found (GM-54)'
    commit 'docs(versions): record the runner (GM-54)'
    commit 'refactor!: drop the old bus (GM-54)'
    commit 'revert: undo the probe (GM-54)'
    expect_pass 'Conventional Commits subjects with the branch key pass' GM-54-review-loop

    repository GM-54-review-loop
    commit 'add the review loop'
    expect_fail 'a subject without a type or key fails' GM-54-review-loop 'add the review loop: the subject is not'

    repository GM-54-review-loop
    commit 'feat: add the review loop'
    expect_fail 'a subject without a key fails' GM-54-review-loop 'feat: add the review loop: the subject is not'

    repository GM-54-review-loop
    commit 'feature: add the review loop (GM-54)'
    expect_fail 'an unknown type fails' GM-54-review-loop 'feature: add the review loop (GM-54): the subject is not'

    repository GM-54-review-loop
    commit 'feat(Identity): add the review loop (GM-54)'
    expect_fail 'an upper-case scope fails' GM-54-review-loop 'the subject is not'

    repository GM-54-review-loop
    commit 'feat: add the review loop GM-54'
    expect_fail 'a key outside parentheses fails' GM-54-review-loop 'the subject is not'

    repository GM-54-review-loop
    commit 'feat: add the review loop (GM-51)'
    expect_fail "another story's key fails" GM-54-review-loop "the subject's key is not GM-54"

    repository GM-54-review-loop
    commit 'feat: add the review loop (GM-54)'
    commit 'wip'
    commit 'fix: tidy up (GM-54)'
    expect_fail 'one bad commit among good ones fails and is named' GM-54-review-loop 'wip: the subject is not' '1 problem(s)'
}

check_trailers() {
    echo '== Trailers'
    for trailer in 'Co-Authored-By: Someone <someone@example.invalid>' 'co-authored-by: someone <someone@example.invalid>' \
        'Co-Authored-By : Someone <someone@example.invalid>'; do
        repository GM-54-review-loop
        commit "feat: add the review loop (GM-54)

$trailer"
        expect_fail "a trailer \"${trailer%%:*}:\" fails" GM-54-review-loop 'it has a Co-Authored-By trailer'
    done
    repository GM-54-review-loop
    commit 'docs: explain why there is no Co-Authored-By trailer (GM-54)

The body may mention co-authored-by: in the middle of a line.'
    expect_pass 'a mention of the trailer that is not a trailer passes' GM-54-review-loop
}

check_merges() {
    echo '== Merge commits'
    repository GM-54-review-loop
    commit 'feat: add the review loop (GM-54)'
    git_ switch --quiet main
    commit 'chore: move main on (GM-2)'
    git_ switch --quiet GM-54-review-loop
    git_ merge --quiet --no-edit --no-ff -m 'chore: merge main (GM-54)' main
    expect_fail 'a merge commit on the branch fails' GM-54-review-loop 'it is a merge commit: rebase onto main instead'
}

check_edges() {
    echo '== Edge cases'
    repository GM-54-review-loop
    expect_pass 'a branch without commits passes' GM-54-review-loop

    repository GM-54-review-loop
    commit 'feat: add the review loop (GM-54)'
    output=$(cd "$work" && sh "$root/tools/check-conventions" no-such-base HEAD GM-54-review-loop 2>&1)
    status=$?
    if [ "$status" -eq 2 ]; then
        ok 'an unknown base stops with status 2'
    else
        fail 'an unknown base does not stop with status 2'
        printf '%s\n' "$output" | indent
    fi
    for arguments in '"" HEAD GM-54-review-loop' 'main "" GM-54-review-loop' 'main' 'main HEAD GM-54-review-loop extra'; do
        output=$(cd "$work" && eval "sh \"\$root/tools/check-conventions\" $arguments" 2>&1)
        status=$?
        if [ "$status" -eq 2 ]; then
            ok "arguments $arguments stop with the usage"
        else
            fail "arguments $arguments do not stop with the usage"
            printf '%s\n' "$output" | indent
        fi
    done

    output=$(cd "$work" && GITHUB_HEAD_REF=GM-54-review-loop sh "$root/tools/check-conventions" main HEAD 2>&1)
    status=$?
    if [ "$status" -eq 0 ] && printf '%s\n' "$output" | grep -qx 'ok    branch GM-54-review-loop'; then
        ok 'without a branch argument it checks GITHUB_HEAD_REF'
    else
        fail 'without a branch argument it does not check GITHUB_HEAD_REF'
        printf '%s\n' "$output" | indent
    fi
    output=$(cd "$work" && unset GITHUB_HEAD_REF && sh "$root/tools/check-conventions" main HEAD 2>&1)
    status=$?
    if [ "$status" -eq 0 ] && printf '%s\n' "$output" | grep -qx 'ok    branch GM-54-review-loop'; then
        ok 'without either it checks the current branch'
    else
        fail 'without either it does not check the current branch'
        printf '%s\n' "$output" | indent
    fi
    # shellcheck disable=SC2016
    output=$(cd "$work" && GITHUB_HEAD_REF='GM-54-review$(touch injected)`touch injected`' \
        sh "$root/tools/check-conventions" main HEAD 2>&1)
    status=$?
    if [ "$status" -eq 1 ] && [ ! -e "$work/injected" ] && printf '%s\n' "$output" | grep -qF 'branch GM-54-review$(touch injected)'; then
        ok 'a branch name with shell syntax is checked as text and fails'
    else
        fail 'a branch name with shell syntax is not checked as text'
        printf '%s\n' "$output" | indent
    fi
}

main() {
    check_branches
    check_subjects
    check_trailers
    check_merges
    check_edges
    rm -rf "$work"

    if [ "$failures" -gt 0 ]; then
        printf '\n== %s check(s) failed\n' "$failures"
        exit 1
    fi
    printf '\n== all checks passed\n'
}

main "$@"
