"use strict";
// P0 #339: offline reference lookup candidate. No production integration or interpolation.
function lookup(dataset, input) {
  const empty = status => ({status, evYen:null, references:[]});
  if (!input || !Number.isSafeInteger(input.games) || input.games<0 || typeof input.conditionId!=="string" || typeof input.exchangeBasis!=="string" || typeof input.counterType!=="string") return empty("invalid_input");
  if (!Array.isArray(dataset)) return empty("invalid_data");
  const matches=dataset.filter(r=>r && r.conditionId===input.conditionId && r.exchangeBasis===input.exchangeBasis && r.counterType===input.counterType);
  if(matches.length!==1) return empty(matches.length?"ambiguous_data":"missing_condition");
  const row=matches[0];
  if(typeof row.sourceRevision!=="string" || !row.sourceRevision.trim() || !Array.isArray(row.points) || !row.points.length || !["exact_only","neighbor_reference"].includes(row.policy)) return empty("invalid_data");
  const points=row.points.slice();
  if(points.some(p=>!p || !Number.isSafeInteger(p.games) || p.games<0 || !Number.isFinite(p.evYen))) return empty("invalid_data");
  points.sort((a,b)=>a.games-b.games);
  if(points.some((p,i)=>i>0 && p.games===points[i-1].games)) return empty("invalid_data");
  const g=input.games;
  if(g<points[0].games || g>points[points.length-1].games) return empty("out_of_range");
  const exact=points.find(p=>p.games===g);
  if(exact) return {status:"exact",evYen:exact.evYen,references:[{games:g,evYen:exact.evYen}],sourceRevision:row.sourceRevision};
  if(row.policy==="exact_only") return empty("missing_point");
  const upper=points.findIndex(p=>p.games>g);
  return {status:"neighbor_reference",evYen:null,references:[points[upper-1],points[upper]].map(p=>({games:p.games,evYen:p.evYen})),sourceRevision:row.sourceRevision};
}
function selfTest(lookup) {
 const row={conditionId:"demo",exchangeBasis:"demo-rate",counterType:"lcd",sourceRevision:"synthetic-v1",policy:"neighbor_reference",points:[{games:0,evYen:-100},{games:50,evYen:0},{games:100,evYen:100}]};
 const input={conditionId:"demo",exchangeBasis:"demo-rate",counterType:"lcd",games:50};
 const tests=[
 ["zero EV",lookup([row],input).evYen===0],
 ["zero games",lookup([row],{...input,games:0}).evYen===-100],
 ["25G reference",lookup([row],{...input,games:25}).status==="neighbor_reference"&&lookup([row],{...input,games:25}).evYen===null],
 ["upper boundary",lookup([row],{...input,games:100}).evYen===100],
 ["out of range",lookup([row],{...input,games:101}).status==="out_of_range"],
 ["negative",lookup([row],{...input,games:-1}).status==="invalid_input"],
 ["blank",lookup([row],{...input,games:""}).status==="invalid_input"],
 ["condition change",lookup([row],{...input,conditionId:"other"}).evYen===null],
 ["exchange change",lookup([row],{...input,exchangeBasis:"other"}).status==="missing_condition"],
 ["counter mismatch",lookup([row],{...input,counterType:"counter"}).status==="missing_condition"],
 ["duplicate condition",lookup([row,row],input).status==="ambiguous_data"],
 ["duplicate point",lookup([{...row,points:[...row.points,row.points[0]]}],input).status==="invalid_data"],
 ["NaN",lookup([{...row,points:[{games:50,evYen:NaN}]}],input).status==="invalid_data"],
 ["exact only",lookup([{...row,policy:"exact_only"}],{...input,games:25}).status==="missing_point"],
 ["missing revision",lookup([{...row,sourceRevision:""}],input).status==="invalid_data"],
 ["neighbor bounds",lookup([row],{...input,games:75}).references.map(p=>p.games).join(",")==="50,100"]
 ];
 if(tests.some(t=>!t[1])) throw Error(JSON.stringify(tests));
 return tests;
}
module.exports={lookup,selfTest};
if(require.main===module) console.log(JSON.stringify(selfTest(lookup)));
