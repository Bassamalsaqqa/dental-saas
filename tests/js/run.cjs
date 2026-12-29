'use strict';
// Discover new regressions automatically. Only the two database-backed mobile
// entries use the separate preflighted test profile.
const { readdirSync } = require('node:fs');
const { spawnSync } = require('node:child_process');
const mobile = new Set(['PR2DoctorIdentityMobileTest.cjs', 'ScheduleImpactMobileTest.cjs']);
const isolated = process.argv.includes('--mobile');
const files = readdirSync(__dirname).filter(name =>
    name.endsWith('Test.cjs') && mobile.has(name) === isolated).sort();
if (!files.length || (isolated && files.length !== mobile.size)) throw Error('Incomplete JavaScript suite');
console.log('Running ' + files.length + (isolated ? ' preflighted mobile' : ' JavaScript') + ' test files');
const result = spawnSync(process.execPath, ['--test', '--test-concurrency=1',
    ...files.map(name => 'tests/js/' + name)], {stdio:'inherit'});
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;
