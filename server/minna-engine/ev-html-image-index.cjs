"use strict";
function extract(html){let heading="",out=[];for(const m of html.matchAll(/<h[234]\b[^>]*>([\s\S]*?)<\/h[234]>|<img\b[^>]*>/gi)){if(m[1]!==undefined){heading=m[1].replace(/<[^>]*>/g,"").trim();continue}const src=m[0].match(/\bsrc="([^"]+)"/i)?.[1];if(!src||!heading||!src.startsWith("./"))continue;const name=src.split("/").pop();if(!name||!/\.(png|jpe?g|webp|gif)(?:\?.*)?$/i.test(name))continue;out.push({heading,name});}return out}
module.exports={extract};
