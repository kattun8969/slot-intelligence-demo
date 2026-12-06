"use strict";
// P0 #339: offline estimates only. Average coin consumption is NOT a guaranteed maximum. Never substitute ceiling travel time for expected total play duration.
function metrics(input) {
 const result={hourlyYen:null,remainingGames:null,estimatedMedals:null,estimatedCashYen:null,estimatedMinutes:null};
 if(!input || typeof input!=="object") return result;
 const positive=v=>Number.isFinite(v)&&v>0;
 const nonnegative=v=>Number.isFinite(v)&&v>=0;
 if(Number.isFinite(input.evYen)&&positive(input.expectedPlayMinutes)) result.hourlyYen=Math.round(input.evYen*60/input.expectedPlayMinutes);
 if(!Number.isSafeInteger(input.games)||input.games<0||!Number.isSafeInteger(input.ceilingGames)||input.ceilingGames<0||typeof input.counterType!=="string"||!input.counterType||input.counterType!==input.ceilingCounterType||input.games>input.ceilingGames) return result;
 result.remainingGames=input.ceilingGames-input.games;
 if(positive(input.gamesPer50Medals)) {
  result.estimatedMedals=Math.ceil(result.remainingGames*50/input.gamesPer50Medals);
  if(positive(input.medalsPer1000Yen)&&nonnegative(input.heldMedals)) result.estimatedCashYen=Math.ceil(Math.max(0,result.estimatedMedals-input.heldMedals)/input.medalsPer1000Yen)*1000;
 }
 if(positive(input.gamesPerHour)) result.estimatedMinutes=Math.ceil(result.remainingGames*60/input.gamesPerHour);
 return result;
}
function selfTest(metrics) {
 const x={evYen:1000,expectedPlayMinutes:30,games:400,ceilingGames:700,counterType:"lcd",ceilingCounterType:"lcd",gamesPer50Medals:30,medalsPer1000Yen:50,heldMedals:100,gamesPerHour:600};
 const a=metrics(x);
 const t=[["hourly",a.hourlyYen===2000],["remaining",a.remainingGames===300],["medals",a.estimatedMedals===500],["cash",a.estimatedCashYen===8000],["time",a.estimatedMinutes===30],["mismatch",metrics({...x,ceilingCounterType:"counter"}).remainingGames===null],["missing duration",metrics({...x,expectedPlayMinutes:0}).hourlyYen===null],["no rate",metrics({...x,gamesPer50Medals:0}).estimatedCashYen===null],["no held medals",metrics({...x,heldMedals:undefined}).estimatedCashYen===null],["sufficient medals",metrics({...x,heldMedals:600}).estimatedCashYen===0],["at ceiling",metrics({...x,games:700}).estimatedMedals===0],["past ceiling",metrics({...x,games:701}).remainingGames===null],["negative EV",metrics({...x,evYen:-1000}).hourlyYen===-2000]];
 if(t.some(v=>!v[1])) throw Error(JSON.stringify(t));return t;
}
module.exports={metrics,selfTest};
if(require.main===module) console.log(JSON.stringify(selfTest(metrics)));
