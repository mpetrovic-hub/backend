#!/usr/bin/env python3
"""Exercise the fixed archive-health starts in isolated Linux.

Run with python3 tests/archive-health-starter-tests.py. Uses local PHP, POSIX
permissions, and an unprivileged user. No connection to either host.
"""
import json
import os
from pathlib import Path
import pwd
import re
import shlex
import subprocess
import tempfile
import unittest


REPO = Path(__file__).resolve().parent.parent
TEMPLATES = REPO / 'tools/database/archive-health-access'
SSH_STARTER = '/home/u367252972/bin/kiwi-archive-health-ssh'
FRESHNESS_STARTER = '/home/u367252972/bin/kiwi-archive-health-freshness'
REQUEST = '{"schema_version":1,"attempt_id":null}\n'


class StarterTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='kiwi-health-starters-')
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.root.chmod(0o755)
        self.owner = pwd.getpwnam('nobody') if os.getuid() == 0 else pwd.getpwuid(os.getuid())
        self.identity = {}
        if os.getuid() == 0:
            self.identity = {'user': self.owner.pw_uid, 'group': self.owner.pw_gid, 'extra_groups': []}

    def make_starter(self, template, path, mode):
        local = self.root / Path(path).name
        wrapper = (TEMPLATES / template).read_text()
        wrapper = wrapper.replace('/ABSOLUTE/WORDPRESS_ROOT', str(self.root))
        wp_fixture = shlex.quote(str(REPO / 'tests/fixtures/archive-health-starter-wp.php'))
        wrapper = wrapper.replace('/usr/local/bin/wp', wp_fixture)
        local.write_text(wrapper)
        if os.getuid() == 0:
            os.chown(local, self.owner.pw_uid, self.owner.pw_gid)
        local.chmod(mode)
        return local

    def ssh_command(self):
        options = (TEMPLATES / 'authorized_keys.example').read_text()
        forced_command = re.search(r'command="([^"]+)"', options).group(1)
        return forced_command.replace('/ABSOLUTE/PROTECTED/kiwi-archive-health-ssh', SSH_STARTER)

    def cron_entry(self):
        cron = (TEMPLATES / 'production-freshness-cron.example').read_text().splitlines()
        entries = [line for line in cron if line.strip() and not line.startswith('#')]
        self.assertEqual(1, len(entries))
        return entries[0].split(maxsplit=5)

    def start(self, command, action='', args=(), request=REQUEST):
        argv = shlex.split(command)
        argv[-1] = str(self.root / Path(argv[-1]).name)
        return subprocess.run([*argv, *args], input=request,
                              env={'PATH': '/usr/bin:/bin', 'SSH_ORIGINAL_COMMAND': action},
                              capture_output=True, text=True, timeout=15, **self.identity)

    def test_existing_cron_keeps_0500_utc_and_uses_the_bounded_fixed_command(self):
        minute, hour, day, month, weekday, command = self.cron_entry()
        self.assertEqual(('0', '5', '*', '*', '*'), (minute, hour, day, month, weekday))
        self.assertEqual('/bin/sh /home/u367252972/bin/kiwi-archive-health-freshness', command)
        self.assertEqual(58, len(command))
        self.assertLessEqual(len(command), 255)

    def test_ssh_key_keeps_its_fixed_source_and_strict_host_key_controls(self):
        options = (TEMPLATES / 'authorized_keys.example').read_text()
        self.assertIn('from="VPS_EGRESS_IP",restrict,command=', options)
        self.assertEqual('/bin/sh /home/u367252972/bin/kiwi-archive-health-ssh', self.ssh_command())
        ssh_config = (TEMPLATES / 'ssh_config.example').read_text().splitlines()
        settings = {line.strip() for line in ssh_config}
        self.assertIn('StrictHostKeyChecking yes', settings)
        self.assertIn('UserKnownHostsFile /ABSOLUTE/INDEPENDENTLY_VERIFIED/known_hosts', settings)
        self.assertIn('UpdateHostKeys no', settings)

    def test_forced_ssh_status_runs_at_0700_and_0644(self):
        starter = self.make_starter('production-forced-command.sh.example', SSH_STARTER, 0o700)
        for mode in (0o700, 0o644):
            with self.subTest(mode=oct(mode)):
                starter.chmod(mode)
                result = self.start(self.ssh_command(), 'status')
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual('', result.stderr)
                status = json.loads(result.stdout)
                self.assertEqual('ok', status['result'])
                self.assertEqual('status', status['command'])
                self.assertIsNone(status['state']['active_attempt_id'])
                self.assertEqual([], status['open_incidents'])

    def test_ssh_only_accepts_the_four_literal_action_names_and_no_arguments(self):
        self.make_starter('production-forced-command.sh.example', SSH_STARTER, 0o700)
        for action in ('status', 'export', 'result', 'fail'):
            with self.subTest(action=action):
                # The invalid test request reaches the real PHP transport only for an allowed action.
                result = self.start(self.ssh_command(), action, request='{}')
                self.assertEqual(2, result.returncode)
                self.assertEqual('error', json.loads(result.stdout)['result'])
                self.assertEqual('', result.stderr)

        for action, args in (('', ()), ('unknown', ()), ('status extra', ()), ('status', ('extra',))):
            with self.subTest(action=action, args=args):
                result = self.start(self.ssh_command(), action, args)
                self.assertEqual(2, result.returncode)
                self.assertEqual('', result.stdout + result.stderr)

    def test_daily_starter_completes_at_0700_and_0644(self):
        starter = self.make_starter('production-freshness.sh.example', FRESHNESS_STARTER, 0o700)
        for mode in (0o700, 0o644):
            with self.subTest(mode=oct(mode)):
                starter.chmod(mode)
                result = self.start(self.cron_entry()[-1], request='')
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual('', result.stderr)
                status = json.loads(result.stdout)
                self.assertEqual('ok', status['result'])
                self.assertEqual('freshness', status['command'])
                self.assertEqual('2026-03-20T05:00:00.000000Z', status['state']['activated_at'])
                self.assertEqual('2026-03-21T05:00:00.000000Z', status['state']['last_freshness_completed_at'])
                self.assertEqual('none', status['incident_action'])

    def test_missing_and_unreadable_starters_fail_before_producing_a_result(self):
        starts = [
            ('production-forced-command.sh.example', self.ssh_command(), SSH_STARTER, 'status', REQUEST),
            ('production-freshness.sh.example', self.cron_entry()[-1], FRESHNESS_STARTER, '', ''),
        ]
        for template, command, path, action, request in starts:
            for condition in ('missing', 'unreadable'):
                with self.subTest(starter=Path(path).name, condition=condition):
                    if condition == 'unreadable':
                        self.make_starter(template, path, 0o000)
                    result = self.start(command, action, request=request)
                    self.assertNotEqual(0, result.returncode)
                    self.assertEqual('', result.stdout)
                    self.assertIn(Path(path).name, result.stderr)


if __name__ == '__main__':
    unittest.main()
