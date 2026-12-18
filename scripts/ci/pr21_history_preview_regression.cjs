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
function preview(rows, ids, shapeCount = 106) {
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
    vm.runInNewContext(script, {patientHistorySnapshotData:rows, document}, {timeout:1000});
    return {available:!container.hidden, warning:!warning.hidden, overlays};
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
