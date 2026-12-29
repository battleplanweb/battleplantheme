(()=>{
const root=document.currentScript.parentElement, {end,pages}=JSON.parse(root.querySelector('script').textContent);
const date=i=>new Date((end-i*28)*86400000).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'});
const fmt=n=>n==null?'—':n.toLocaleString('en-US'), pos=m=>m?m[0].toFixed(1):'—';
const diff=s=>s[0]&&s[1]?Math.round((s[1][0]-s[0][0])*10)/10:null;
const count=f=>pages.filter(f).length;
root.innerHTML=`<h3 class="sp-section__title">Google page rankings</h3><div class="sp-help-text">US web search · Average position over 28 days · Position 1 is best<br>Periods ending ${date(0)}, ${date(1)} and ${date(2)}. Missing data appears as —.</div>
<div class="tiles sp-stats">${[['Eligible pages',pages.length],['Position reported',count(r=>r[1][0])],['Top 10 average',count(r=>r[1][0]?.[0]<=10)],['Losing ground',count(r=>diff(r[1])<0)],['Pages scanned',count(r=>r[2]!=null)],['Index verdicts',count(r=>r[3]&&r[3][0]!=='unknown')]].map(([k,v])=>`<div class="sp-stat"><b class="sp-stat__value">${v}</b><span class="sp-stat__label">${k}</span></div>`).join('')}</div>
<div class="sp-control sp-control--lead"><svg class="sp-icon sp-control__icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><input class="sp-input" type="search" aria-label="Filter page URLs" placeholder="Find a page"></div><div class="sp-toolbar sp-toolbar-filters"><select class="sp-select" aria-label="Page filter"><option>All pages</option><option>Improving</option><option>Declining</option><option>Positions 11–20</option><option>No position</option><option>Index or canonical issue</option><option>Scan pending or unavailable</option><option>Position reported</option><option>Top 10 average</option><option>Scanned pages</option><option>Index verdicts</option></select><select class="sp-select" aria-label="Sort pages"><option>Review first</option><option>Best position</option><option>Biggest decline</option><option>Most clicks</option><option>Most impressions</option><option>Page URL</option></select></div>
<div class="bp-columns sp-help-text"><span>Page</span><span>Latest</span><span>28d earlier</span><span>56d earlier</span><span>Change</span><span>Clicks</span><span>Impressions</span></div><div class="results sp-list sp-card sp-card--flush"></div><footer class="sp-toolbar"><span></span><button class="unique sp-btn sp-btn--sm" type="button">Previous</button><button class="unique sp-btn sp-btn--sm" type="button">Next</button></footer>`;
const [filter,sort]=root.querySelectorAll('select'),input=root.querySelector('input'),results=root.querySelector('.results'),[prev,next]=root.querySelectorAll('button');
let offset=0;
function plot(s){
 const n=s.length, w=360, data=s.filter(Boolean).map(m=>m[0]),lo=1,hi=Math.max(20,...data);
 if(!data.length)return '<p class="sp-help-text">No position data in these periods.</p>';
 let svg='<line x1="38" y1="18" x2="'+(w-38)+'" y2="18" stroke="var(--sp-line)" stroke-dasharray="3 4"/>',last=null;
 for(let i=n-1;i>=0;i--){
 const x=38+(w-76)*(n-1-i)/(n-1),v=s[i]?.[0],y=18+36*(v-lo)/(hi-lo);
 const show=w/n>55||i===0||i===n-1;
 if(show)svg+=`<text x="${x}" y="80">${date(i).split(',')[0]}</text>`;
 if(v==null){last=null;continue}
 if(last)svg+=`<line x1="${last.x}" y1="${last.y}" x2="${x}" y2="${y}" stroke="var(--sp-brand)" stroke-width="2"/>`;
 svg+=`<circle cx="${x}" cy="${y}" r="3.7" fill="var(--sp-brand)"><title>${date(i)} · ${pos(s[i])}</title></circle>`;
 if(show)svg+=`<text x="${x}" y="${y-7}">${pos(s[i])}</text>`;
 last={x,y};
 }
 return `<svg role="img" aria-label="Average positions, oldest first ${s.slice().reverse().map(pos).join(', ')}" viewBox="0 0 ${w} 88" class="bp-plot sp-help-text" fill="var(--sp-ink-2)" text-anchor="middle">${svg}</svg>`;
}
const issue=r=>r[3]&&(['error','excluded'].includes(r[3][0])||r[3].includes('different'));
function render(){
 const rows=pages.filter(r=>r[0].toLowerCase().includes(input.value.toLowerCase())&&[true,diff(r[1])>0,diff(r[1])<0,r[1][0]?.[0]>10&&r[1][0][0]<=20,!r[1][0],issue(r),r[2]==null,!!r[1][0],r[1][0]?.[0]<=10,r[2]!=null,r[3]&&r[3][0]!=='unknown'][filter.selectedIndex]);
 const score=r=>{const s=r[1],m=s[0];return [issue(r)?-1e10:Math.min(0,(m?.[1]??0)-(s[1]?.[1]??0))*(m?1:0)*100000+(diff(s)??1000),m?.[0]??1e6,diff(s)??1e6,-(m?.[1]??-1),-(m?.[2]??-1),0][sort.selectedIndex]};
 rows.sort((a,b)=>score(a)-score(b)||a[0].localeCompare(b[0]));
 results.innerHTML=rows.slice(offset,offset+20).map(([p,s,f,idx,incoming,out])=>{
 const d=diff(s),change=d==null?'—':d===0?'0':(d>0?'▲ ':'▼ ')+Math.abs(d).toFixed(1);
 const labels=['Latest','28d earlier','56d earlier','Change','Clicks','Impressions'];
 const details=f==null?'Scan pending or unavailable':(['Title','H1','Description','Main paragraphs'].map((name,i)=>name+((f&(1<<i))?' found':' unconfirmed')).join(' · ')+(f&16?' · Multiple H1s':''));
 return `<article><div class="bp-columns"><b>${p}</b>${[pos(s[0]),pos(s[1]),pos(s[2]),change,fmt(s[0]?.[1]),fmt(s[0]?.[2])].map((val,i)=>`<span class="bp-cell ${i===3?(d>0?'sp-fleet-delta-pos':d<0?'sp-fleet-delta-neg':''):''}"><small class="sp-help-text">${labels[i]}</small>${val}</span>`).join('')}</div><div class="sp-seo-trend">${plot(s)}<strong>${idx?.[0]??'Index status unknown'} · ${idx?.includes('different')?'Canonical mismatch · ':''}Page details</strong><div class="sp-help-text">${details}<br>Google canonical — ${idx?.[1]??'unknown'} · Declared canonical — ${idx?.[2]??'unknown'}<br>Observed linking pages — ${incoming} · Internal destinations — ${fmt(out)}<br>${s.map((m,i)=>date(i)+' · '+(m?pos(m)+' avg. position · '+fmt(m[1])+' clicks · '+fmt(m[2])+' impressions · '+(100*m[1]/m[2]).toFixed(1)+'% CTR':'Unknown')).join('<br>')}</div></div></article>`;
 }).join('')||'<p>No matching pages.</p>';
 root.querySelector('footer span').textContent=rows.length?`${offset+1}–${Math.min(offset+20,rows.length)} of ${rows.length}`:'0 pages';
 prev.disabled=!offset;next.disabled=offset+20>=rows.length;
}
for(const el of [input,filter,sort])el.oninput=()=>{offset=0;render()};
prev.onclick=()=>{offset-=20;render()};next.onclick=()=>{offset+=20;render()};
render();
let width=results.clientWidth;new ResizeObserver(()=>{if(results.clientWidth!==width){width=results.clientWidth;render()}}).observe(results);
})();

