/* Corrected historical preview behavior. Synthetic DOM, no database or stored snapshots. */
'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=path.resolve(__dirname,'../..'),source=fs.readFileSync(path.join(root,'app/Views/patient/odontogram_versions.php'),'utf8');
// Substitute only the two constant expressions. Never execute the view as PHP.
const {execFileSync} = require('node:child_process');
const evidence = JSON.parse(execFileSync('php', ['-r', String.raw`
    require 'app/Services/ChartEvidence.php';
    use App\Services\ChartEvidence;
    echo json_encode(['COLORS'=>ChartEvidence::COLORS, 'SHAPES'=>ChartEvidence::SHAPES], JSON_THROW_ON_ERROR);
`], {cwd:root,encoding:'utf8'}));
const script=source.slice(source.indexOf("    document.addEventListener('DOMContentLoaded'"),source.lastIndexOf('</script>'))
    .replace(/<\?= json_encode\(ChartEvidence::(COLORS|SHAPES)\) \?>/g, (_, key) => JSON.stringify(evidence[key]));
assert(!script.includes('<?'));
assert.equal(evidence.COLORS.cavity, '#fbbf24');
assert.deepEqual(evidence.SHAPES, [0,0,0,105,33,23,0,33]);
const miniSource = fs.readFileSync(path.join(root,'app/Views/patient/partials/history_runtime.php'),'utf8');
const miniScript = miniSource.slice(miniSource.indexOf('function initPatientMiniOdontogramPreview()'),
    miniSource.indexOf('    // Global variables for filtering'))
    .replace(/<\?= json_encode\(\\App\\Services\\ChartEvidence::(COLORS|SHAPES)\) \?>/g, (_, key) => JSON.stringify(evidence[key]));
assert(!miniScript.includes('<?'));
function preview(rows, ids, shapeCount = 106, mini = false) {
    const overlays = [], warning = {hidden:false};
    const shapes = Array.from({length:shapeCount}, (_, index) => ({
        cloneNode: () => ({index, removeAttribute(){}, setAttribute(k,v){this[k]=v}})
    }));
    const groups = ids.map(id => ({
        id,
        querySelectorAll: selector => selector === 'path, polygon, rect, circle, ellipse' ? shapes : [],
        appendChild: overlay => overlays.push({id,...overlay})
    }));
    const container = {
        hidden:true,
        querySelectorAll: selector => groups.filter(g => selector.includes('[id="'+g.id+'"]'))
    };
    const document = {
        getElementById: id => id === 'patientHistoryOdontogramPreview' ? container :
            id === 'patientHistoryPreviewUnavailable' ? warning : {hidden:true},
        addEventListener: (_, callback) => callback()
    };
    if (mini) {
        const svg = {querySelector: selector => groups.find(group => selector === '#' + group.id)};
        const wrapper = {querySelector: selector => selector === 'svg' ? svg : null};
        document.querySelector = selector => selector === '.patient-odontogram-mini-svg' ? wrapper : null;
        vm.runInNewContext(miniScript + '\ninitPatientMiniOdontogramPreview();',
            {patientMiniOdontogramData:rows, document}, {timeout:1000});
    } else {
        vm.runInNewContext(script, {patientHistorySnapshotData:rows, document}, {timeout:1000});
    }
    return {available:!container.hidden, warning:!warning.hidden, overlays};
}
// Supply every destination so a neighboring tooth is a viable (but incorrect) match.
const fixture = [
    [1,'cavity'], [4,'crown'], [8,'crown'], [9,'cavity'], [13,'crown'], [16,'cavity'],
    [17,'crown'], [22,'cavity'], [24,'crown'], [25,'cavity'], [31,'healthy'], [32,'crown']
].map(([tooth_number, condition_type]) => ({tooth_number, condition_type}));
const destinations = Array.from({length:32}, (_, i) => 'tooth-' + (i + 1));
const expected = [
    ['tooth-1',0,'#fbbf24'], ['tooth-4',105,'#a855f7'], ['tooth-8',33,'#a855f7'],
    ['tooth-9',0,'#fbbf24'], ['tooth-13',33,'#a855f7'], ['tooth-16',33,'#fbbf24'],
    ['tooth-17',0,'#a855f7'], ['tooth-22',23,'#fbbf24'], ['tooth-24',33,'#a855f7'],
    ['tooth-25',0,'#fbbf24'], ['tooth-32',33,'#a855f7']
];
for (const mini of [false, true]) {
    const {overlays} = preview(fixture, destinations, 106, mini);
    assert.deepEqual(overlays.map(({id,index,fill}) => [id,index,fill]), expected,
        (mini ? 'Mini' : 'History') + ' destination, native shape and fill');
}
const incomplete = preview([1,4].map(tooth_number => ({tooth_number,condition_type:'cavity'})), ['tooth-1','tooth-4'], 105);
assert.deepEqual(incomplete, {available:false,warning:true,overlays:[]}, 'Missing native shape prevents partial painting');
const empty = preview([], ['tooth-1']);
assert.equal(empty.available, false, 'An empty saved list must not reveal an assessed-looking chart');
assert.equal(empty.warning, true, 'An empty saved list must retain its unavailable state');
assert.equal(empty.overlays.length, 0);
let result=preview([1,16,17,32].map(tooth_number=>({tooth_number,condition_type:'cavity'})),['tooth-1','tooth-16','tooth-17','tooth-32']);assert(result.available);assert.equal(result.overlays.length,4);assert(result.overlays.every(x=>x.fill===evidence.COLORS.cavity&&x.opacity==='1'&&x['fill-opacity']==='0.38'));
assert.deepEqual(result.overlays.map(x=>x.index),[0,33,0,33]);
for(const [rows,ids] of [
 [null,['tooth-1']],
 [[{tooth_number:0,condition_type:'cavity'}],['tooth-1']],[[{condition_type:'cavity'}],['tooth-1']],[[{tooth_number:33,condition_type:'cavity'}],['tooth-33']],[[{tooth_number:'tooth-1',condition_type:'cavity'}],['tooth-1']],
 [[{tooth_number:1,condition_type:'cavity'},{tooth_number:1,condition_type:'crown'}],['tooth-1']],[[{tooth_number:1,condition_type:'unsupported'}],['tooth-1']],[[{tooth_number:1,condition_type:'cavity'}],[]],[[{tooth_number:1,condition_type:'cavity'}],['tooth-1','tooth-1']],[[{tooth_number:1,condition_type:'cavity'}],['tooth-1','tooth1']]
]){result=preview(rows,ids);assert(!result.available);assert(result.warning);assert.equal(result.overlays.length,0)}
assert(preview([{tooth_number:1,condition_type:'crown'}],['tooth1']).available);const healthy=preview([{tooth_number:1,condition_type:'healthy'}],['tooth-1']);assert(healthy.available);assert.equal(healthy.warning,false);assert.equal(healthy.overlays.length,0);
console.log('PASS: exact unique mapping, preserved colors, extremes, supported legacy identity and fail-closed malformed/ambiguous history.');
