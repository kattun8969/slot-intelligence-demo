"""Regression against an operator-supplied saved WordPress HTML, not a fixture."""
import json
import re
import subprocess
import sys
from pathlib import Path
from ev_published_table_intake import extract

source = Path(sys.argv[1]).read_bytes()
config = dict(table_id="ly-tables", panel_id="ly-calculator",
              scenario_id="ly-scenario",
              expected_machine_url="https://kajiplus.info/slot-machines/lycoris-recoil/")
candidate = extract(source, **config)
assert candidate["status"] == "unapproved_snapshot"
# Independent original-markup check, specific to this saved WordPress schema.
scope = source.decode().split('<div id="ly-tables">', 1)[1].split('<h3', 1)[0]
expected = []
for block in re.findall(r'<details\b.*?</details>', scope, re.S):
    rows = re.findall(r'<tr><th scope="row">(\d+)G</th><td>([+−\d,-]+)円</td><td>([^<]+)</td></tr>', block)
    expected.append([(int(g), int(y.replace(",", "").replace("−", "-")), grade) for g,y,grade in rows])
actual = [[(p["games"], p["evYen"], p["publishedRating"]) for p in d["points"]] for d in candidate["dataset"]]
assert expected == actual and all(expected)
# Failure tests mutate the actual source, not fabricated numeric tables.
def rejects(changed, **overrides):
    try:
        extract(changed, **(config | overrides))
    except ValueError:
        return
    raise AssertionError("Invalid source accepted")
rejects(source, expected_machine_url="https://kajiplus.info/wrong/")
rejects(source.replace(b'id="ly-scenario"', b'id="missing-scenario"', 1))
rejects(source.replace("5枚等価の参考値です。".encode(), "参考値です。".encode(), 1))
first = re.search(rb'<tr><th scope="row">\d+G</th><td>[+\d,-]+\xe5\x86\x86</td><td>[^<]+</td></tr>', source[source.index(b'id="ly-tables"'):]).group()
rejects(source.replace(first, first+first, 1))
rejects(source.replace(first, first.replace(b'G</th>', b'pt</th>'), 1))
rejects(source.replace(first, first.replace(b'\xe5\x86\x86</td>', b'?</td>'), 1))
# Read the existing engine, checking all extracted real points through its interface.
node = r"""
const assert=require('node:assert/strict');
const {lookup,selfTest}=require('./ev-reference-core.cjs');
const data=JSON.parse(require('node:fs').readFileSync(0,'utf8')).dataset;
let exact=0, rejected=0;
for(const row of data){
 const base={conditionId:row.conditionId,exchangeBasis:row.exchangeBasis,counterType:row.counterType};
 for(const point of row.points){
  const r=lookup(data,{...base,games:point.games});
  assert.equal(r.status,'exact');assert.equal(r.evYen,point.evYen);exact++;
 }
 const first=row.points[0].games,last=row.points.at(-1).games;
 const cases=[
  [{games:''},'invalid_input'],[{games:-1},'invalid_input'],
  [{games:last+1},'out_of_range'],[{games:first,conditionId:'unknown'},'missing_condition'],
  [{games:first,exchangeBasis:'46/56'},'missing_condition'],[{games:first,counterType:'lcd'},'missing_condition']
 ];
 const missing=Array.from({length:last-first+1},(_,i)=>first+i).find(g=>!row.points.some(p=>p.games===g));
 if(missing!==undefined)cases.push([{games:missing},'missing_point']);
 for(const [input,status] of cases){
  const r=lookup(data,{...base,...input});assert.equal(r.status,status);assert.equal(r.evYen,null);rejected++;
 }
}
console.log(JSON.stringify({exact,rejected,existingUnitTests:selfTest(lookup).length}));
"""
result = subprocess.run(["node", "-e", node], cwd=Path(__file__).parent,
                        input=json.dumps(candidate), text=True, check=True, capture_output=True)
print(json.dumps({"conditions":len(actual),"sourceRows":sum(map(len,actual)),
                  "invalidSourceTests":6, **json.loads(result.stdout)}))
