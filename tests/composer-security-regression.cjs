'use strict';

// Run with node tests/composer-security-regression.cjs; no dependency installation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const manifest = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'composer.json'), 'utf8'));

function safeCaretMinimum(constraint, minimum) {
	const match = /^\^(\d+)\.(\d+)\.(\d+)$/.exec(constraint || '');
	assert.ok(match, 'Use one explicit, stable caret constraint');
	const version = match.slice(1).map(Number);
	const difference = version.map((part, index) => part - minimum[index]).find(part => part !== 0) || 0;
	assert.ok(difference >= 0, 'The minimum version must include the security fix and its requirements');
}

safeCaretMinimum(manifest['require-dev']['wp-coding-standards/wpcs'], [3, 4, 1]);
safeCaretMinimum(manifest['require-dev']['squizlabs/php_codesniffer'], [3, 13, 5]);
assert.equal(manifest.require?.['wp-coding-standards/wpcs'], undefined, 'WPCS is development-only');
assert.equal(manifest.config['allow-plugins']['dealerdirect/phpcodesniffer-composer-installer'], true);
assert.notEqual(manifest.config['allow-plugins']['*'], true, 'Do not allow all Composer plugins');
for (const event of ['post-install-cmd', 'post-update-cmd']) {
	const commands = [].concat(manifest.scripts?.[event] || []);
	assert.ok(!commands.some(command => /--config-set\s+installed_paths/.test(command)),
		'Let the installer register WPCS, PHPCSUtils and PHPCSExtra together');
}
console.log('PASS: secure development dependency constraints and ruleset registration');
