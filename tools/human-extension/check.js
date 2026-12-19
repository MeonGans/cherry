'use strict';
// One call opens at most one verified disclosure control. No page values leave this function,
// except aggregate counts, status codes and a transient index for checking that one click.
function checkClass(action='read',expected=30,previous=0,pending=-1) {
  if(location.origin!=='https://lms.human.ua') return {status:'site'};
  if(document.readyState==='loading'||!document.body) return {status:'loading'};
  if(expected!==30 || !['step','read'].includes(action)) return {status:'config'};
  const heads = [], tokens = [], subjects = [];
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  const headerMap = new Map([
    ['тематичні','t'], ['1семестр','a'], ['іcеместр','a'], ['ісеместр','a'],
    ['2семестр','b'], ['ііcеместр','b'], ['іісеместр','b']
  ]);
  const splitHeaders = new Set();
  const normalize = s => s.toLowerCase().normalize('NFKC').replace(/[\s\u200b]+/gu,'').replace(/i/g,'і');
  let unresolved = 0;
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    const raw = n.data;
    if (raw.length > 400 || !raw.trim()) continue;
    const label = normalize(raw);
    const kind = headerMap.get(label);
    // Accept only pure numeric text runs and headers. No names or mark values in output.
    const digits = /^\s*(?:[1-9]|1[012])(?:[,;\s]+(?:[1-9]|1[012]))*\s*$/u.test(raw);
    const part = /^(?:і{1,2}|[12]|семестр)$/u.test(label);
    // Gradebook course titles start with a class label such as 7Г or 7-Г.
    const course = /^\s*(?:[1-9]|1[0-2])\s*[-–—]?\s*[а-щьюяіїєґa-z](?=\s|\(|[.·:]|$)/iu;
    const isPrefix = course.test(raw);
    if (!kind && !digits && !part && !isPrefix) continue;
    const parent = n.parentElement;
    if (!parent || parent.closest('script,style,noscript,template,textarea,select,svg,[hidden],[aria-hidden="true"],[role="dialog"],[role="tooltip"]')) continue;
    if (parent.checkVisibility && !parent.checkVisibility({opacityProperty:true,visibilityProperty:true})) continue;
    if (getComputedStyle(parent).visibility !== 'visible') continue;
    // Some headings put the numeral and the word in separate spans.
    if (part) {
      let host=parent;
      let matched=false;
      for (let depth=0; depth<2 && host; depth++,host=host.parentElement) {
        if (host.childElementCount>5) break;
        const combined=host.textContent || '';
        if (combined.length>36) break;
        const pair=headerMap.get(normalize(combined));
        if (pair!=='a' && pair!=='b') continue;
        if (!splitHeaders.has(host)) {
          const box=host.getBoundingClientRect();
          if (box.width>0 && box.height>0) {
            heads.push({x:(box.left+box.right)/2,y:(box.top+box.bottom)/2,h:box.height,kind:pair});
            splitHeaders.add(host);
          }
        }
        matched=true;
        break;
      }
      if (matched || !digits) continue;
    }
    const position = (from, to) => {
      range.setStart(n,from);
      range.setEnd(n,to);
      const rect = range.getBoundingClientRect();
      if (rect.width < 1 || rect.height < 1) return null;
      return {x:(rect.left+rect.right)/2,y:(rect.top+rect.bottom)/2,h:rect.height};
    };
    if (isPrefix && !kind && !digits) {
      const pos = position(0,raw.length);
      if (!pos) continue;
      let title=raw.trim();
      // Support the class code and course name rendered in separate spans.
      let element=parent;
      for (let i=0; i<3 && element; i++,element=element.parentElement) {
        const combined=(element.textContent||'').trim();
        if (combined.length>190 || !course.test(combined) ||
            /\d\s*$/.test(combined) || combined.includes('семестр')) break;
        title=combined;
        if (/добробут/iu.test(title)) break;
      }
      const name = title.replace(course,'').replace(/^\s*\(\s*\d+\s*група\s*\)/iu,'')
         .toLowerCase().replace(/[^а-щьюяіїєґa-z]/gu,'');
      const health = name==='здоровябезпекатадобробут';
      // Retain no name, only row placement and the comparison flag.
      const ownClass = /^\s*7\s*[-–—]?\s*г(?=\s|\(|[.·:]|$)/iu.test(raw);
      subjects.push({...pos, el:parent, health, ownClass});
      continue;
    }
    if (kind) {
      const pos = position(0,raw.length);
      if (pos) heads.push({...pos,kind,el:parent});
    } else {
      for (const m of raw.matchAll(/\d+/g)) {
        const pos = position(m.index, m.index+m[0].length);
        if (pos) tokens.push({...pos, el:parent, value:Number(m[0])});
      }
    }
  }
  // Match the four adjacent labels in a common horizontal heading row.
  heads.sort((a,b)=>a.y-b.y);
  const bands = [];
  for (const h of heads) {
    let band = bands[bands.length-1];
    if (!band || h.y-band[0].y > Math.max(6,0.7*band[0].h)) {
      band = []; bands.push(band);
    }
    band.push(h);
  }
  const grids = [];
  for (const band of bands) {
    band.sort((a,b)=>a.x-b.x);
    if (!band.some(h=>h.kind==='t')) continue;
    if (band.map(h=>h.kind).join('')!=='tatb') { unresolved++; continue; }
    const [t1,a,t2,b] = band;
    const gaps = [a.x-t1.x, t2.x-a.x, b.x-t2.x];
    if (Math.min(...gaps)<30 || Math.max(...gaps)>2.1*Math.min(...gaps)) {
      unresolved++; continue;
    }
    grids.push({
      el:t1.el, labelX:t1.x, labelY:t1.y, rightX:b.x,
      top:Math.max(...band.map(h=>h.y+h.h/2)),
      rows:[], marks:[[],[]], uncertain:false,
      first:[t1.x-gaps[0]/2,(t1.x+a.x)/2],
      second:[(a.x+t2.x)/2,(t2.x+b.x)/2]
    });
  }
  if (!grids.length || unresolved) return {status:'layout',blocks:grids.length,grids:[]};
  let edge=0;
  function panelAt(y) {
    let i=grids.length-1;
    while(i>=0 && grids[i].top>=y) i--;
    return i>=0?grids[i]:null;
  }
  for(const s of subjects) {
    const grid=panelAt(s.y);
    if(grid && s.x<grid.first[0]) grid.rows.push({...s, seq:[[],[]]});
  }
  for(const m of tokens) {
    const grid=panelAt(m.y);
    if(!grid) continue;
    const {first:f,second:s}=grid;
    if([...f,...s].some(x=>Math.abs(x-m.x)<2)) {
      grid.uncertain=true; edge++; continue;
    }
    if(m.x>f[0] && m.x<f[1]) grid.marks[0].push(m);
    if(m.x>s[0] && m.x<s[1]) grid.marks[1].push(m);
  }
  // A mark must belong to a row containing exactly one course label.
  // Avoid assigning a long wrapped sequence to the nearest line of text.
  for(const g of grids) {
    const owners=new Map();
    for(const row of g.rows) {
      for(let p=row.el; p; p=p.parentElement) {
        owners.set(p,owners.has(p)?null:row);
      }
    }
    function findRow(mark) {
      for(let p=mark.el; p; p=p.parentElement) {
        if (owners.has(p)) return owners.get(p);
      }
      return null;
    }
    g.unique=g.rows.filter(row=>row.health).length===1;
    // Only DOM owners are accepted. Flat or ambiguous layouts get no score.
    g.valid=g.rows.length>=2 && g.unique && !g.uncertain && g.rows.every(row=>row.ownClass);
    for(let term=0;term<2;term++) {
      for(const mark of g.marks[term]) {
        const row=findRow(mark);
        if(!row) g.valid=false;
        else row.seq[term].push(mark);
      }
    }
  }
  const points=[0,1,1,1,2,2,2,3,3,4,6,7,10];
  function score(rows,term) {
    let base=0, progress=0, streak=0, count=0;
    for(const row of rows) {
      let anchor=null, run=0;
      const ordered=[...row.seq[term]].sort((a,b)=>Math.abs(a.y-b.y)<Math.min(a.h,b.h)*0.45?a.x-b.x:a.y-b.y);
      for(const m of ordered) {
        const value=m.value;
        count++;
        base+=points[value];
        if(anchor===null) anchor=value;
        if(value-anchor>=2) {
          progress+=value-anchor>=4?4:2;
          anchor=value;
        }
        run=value>=10?run+1:0;
        if(run>=3) streak=5;
      }
    }
    return {base,progress,streak,count,total:base+progress+streak};
  }
  // Scope this pilot to the selected class. Reuse the v0.2 column/row matcher.
  const valid=grids.filter(g=>g.valid);
  const result={status:'read',blocks:grids.length,valid:valid.length,roster:0,
    raw:0,skipped:0,used:0,stars:0,labels:0,unique:0,duplicates:0,
    codeRows:0,codes:0,kind:'none',arrows:0,linked:0,empty:0};
  for(const g of valid) {
    const a=score(g.rows,0), b=score(g.rows.filter(row=>!row.health),0);
    result.raw+=a.count; result.used+=b.count; result.skipped+=a.count-b.count;
    result.stars+=b.total;
    if(!a.count) result.empty++;
  }
  const finish=(status)=>({...result,status});
  if(grids.some(g=>g.rows.some(r=>!r.ownClass))) return finish('class');
  if(grids.length>expected || edge) return finish('structure');
  if(!valid.length) return finish('unready');
  const first=grids[0];
  const visible=el=> (!el.checkVisibility || el.checkVisibility({opacityProperty:true,visibilityProperty:true})) &&
    getComputedStyle(el).visibility==='visible' && !!el.getClientRects().length;
  const leftLimit=first.first[0]+12;
  const note=/\s*\(\s*СФН(?:\s+з\s+\d{1,2}\.\d{1,2}(?:\.\d{2,4})?\.?)?\s*\)\s*$/iu;
  const clean=s=>s.normalize('NFC').replace(/[\u200b-\u200d\ufeff]/gu,'').replace(/[’ʼ‘\u0060]/gu,"'")
    .replace(/[\u2010-\u2014]/gu,'-').trim().replace(note,'').replace(/\s+/gu,' ').trim();
  const proper=s=>s.length>=4 && s.length<=130 && /^[\p{Lu}][\p{L}\p{M}'-]+(?: [\p{Lu}][\p{L}\p{M}'-]+){1,4}$/u.test(s);
  const possible=new Map();
  const namesWalker=document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for(let n=namesWalker.nextNode();n;n=namesWalker.nextNode()){
    if(n.data.length>170||!/\p{Lu}/u.test(n.data)) continue;
    const el=n.parentElement;
    if(!el||el.closest('script,style,noscript,template,textarea,select,svg,[hidden],[aria-hidden=true],[role=dialog],[role=tooltip],nav')||!visible(el))continue;
    range.selectNodeContents(n);
    const nr=range.getBoundingClientRect();
    if(nr.width<2 || nr.height<3 || nr.left>leftLimit || (nr.left+nr.right)/2>leftLimit)continue;
    let choice;
    for(let k=0,node=el;node&&node!==document.body&&k<5;k++,node=node.parentElement) {
      if(node.textContent.length>175)break;
      const rect=node.getBoundingClientRect();
      if(rect.width<4 || rect.height>130 || rect.right>first.labelX+10)continue;
      // innerText keeps line breaks and filters invisible secondary labels.
      const name=clean(node.innerText||node.textContent);
      if(proper(name) && (!choice||name.length>choice.name.length))
        choice={el:node,name,x:rect.left,y:(rect.top+rect.bottom)/2};
    }
    if(choice) possible.set(choice.el,choice);
  }
  const names=[...possible.values()].filter(c=>![...possible.keys()].some(el=>el!==c.el && el.contains(c.el)));
  const linked=new Map();
  for(const g of grids){
    const found=names.filter(c=>Math.abs(c.y-g.labelY)<56 && c.x<g.first[0]);
    if(found.length===1 && !linked.has(found[0])) linked.set(found[0],g);
  }
  result.linked=linked.size;
  const seed=[...linked.keys()][0];
  if(!seed)return finish('names');
  function containsBoth(node,person,grid) {
    return node.contains(person.el) && node.contains(grid.el);
  }
  // A common list must have repeatable sibling containers, each with one name.
  // Do not infer a pupil from the ordinal position of a row.
  let rows=[];
  for(let sample=seed.el;sample?.parentElement && sample!==document.body;sample=sample.parentElement){
    if(!containsBoth(sample,seed,linked.get(seed))) continue;
    const list=sample.parentElement, peers=[];
    for(const child of list.children){
      if(child.tagName!==sample.tagName)continue;
      const children=names.filter(c=>child.contains(c.el)&&Math.abs(c.x-seed.x)<100);
      if(children.length!==1)continue;
      const person=children[0], panels=grids.filter(g=>child.contains(g.el));
      if(panels.length>1 || (panels[0]||null)!==(linked.get(person)||null))continue;
      peers.push({el:child,person,grid:panels[0]});
    }
    if(peers.length>rows.length) rows=peers;
    if(rows.length>=expected)break;
  }
  result.roster=rows.length;
  const completeList=rows.length===expected && rows.filter(r=>r.grid).length===grids.length &&
    linked.size===grids.length;
  const people=completeList?rows.map(r=>r.person):[...linked.keys()];
  result.labels=people.length;
  const freq=new Map();
  for(const p of people) {
    const key=p.name.toLocaleLowerCase('uk');
    freq.set(key,(freq.get(key)||0)+1);
  }
  const singles=values=>{
    const counts=new Map();
    for(const v of values) if(v)counts.set(v,(counts.get(v)||0)+1);
    return [...counts.values()].filter(n=>n===1).length;
  };
  result.unique=[...freq.values()].filter(n=>n===1).length;
  result.duplicates=people.length-result.unique;

  // Only look at explicitly labelled pupil identifiers in the name/header area.
  // Never use an image URL, a generic element id, an array index or an authorization value.
  const keys={student:[],user:[],profile:[]};
  for(const person of people) {
    const row=rows.find(r=>r.person===person);
    const grid=linked.get(person);
    let stop=row?.el;
    if(!stop && grid) {
      stop=person.el;
      while(stop.parentElement && !stop.contains(grid.el))stop=stop.parentElement;
    }
    const ids={student:new Set(),user:new Set(),profile:new Set()};
    const add=(kind,v)=>{if(v && /^[\w-]{1,90}$/.test(v.trim()))ids[kind].add(v.trim());};
    function inspect(el) {
      for(const attr of ['data-student-id','data-pupil-id','data-learner-id'])add('student',el.getAttribute(attr));
      add('user',el.getAttribute('data-user-id'));
      if(el.matches('a[href]')){
        try{
          const u=new URL(el.getAttribute('href'),location.href);
          if(u.origin===location.origin) add('profile',u.pathname.match(/\/(?:students?|pupils?|users?|profiles?)\/([\w-]{1,90})\/?$/i)?.[1]);
        }catch{}
      }
    }
    for(let p=person.el;p&&p!==document.body;p=p.parentElement){
      inspect(p);
      if(p===stop)break;
    }
    if(stop && stop!==document.body) {
      for(const el of stop.querySelectorAll('[data-student-id],[data-pupil-id],[data-learner-id],[data-user-id],a[href]')){
        const r=el.getBoundingClientRect();
        if(r.width && r.left<leftLimit && Math.abs((r.top+r.bottom)/2-person.y)<55)inspect(el);
      }
    }
    for(const [k,set] of Object.entries(ids))keys[k].push(set.size===1?[...set][0]:null);
  }
  for(const [kind,values] of Object.entries(keys)){
    const n=singles(values),coverage=values.filter(Boolean).length;
    if(n>result.codes || (n===result.codes && coverage>result.codeRows)){
      result.kind=kind;result.codes=n;result.codeRows=coverage;
    }
  }
  if(result.linked!==grids.length) return finish('names');
  if(result.duplicates) return finish('duplicate');
  if(valid.length!==grids.length) return finish('unready');
  if(grids.length===expected) return finish(result.empty?'empty':'done');
  if(!completeList) return finish('roster');
  if(pending>=0 && (grids.length<=previous || !rows[pending]?.grid)) return finish('waiting');
  if(previous>0 && grids.length!==previous+1)return finish('changed');

  // Restrict clicks to a disclosure like the one in a manually opened header.
  const deny='a,input,select,textarea,form,[contenteditable=true],[role=menu],[role=menuitem],[role=link],[aria-haspopup],[disabled],[aria-disabled=true],[inert],[hidden]';
  function findArrow(row) {
    const choices=[];
    const right=row.el.getBoundingClientRect().right;
    const selector='button,[role=button],[aria-expanded],svg,i,[class*="angle-" i],[class*="arrow" i],[class*="expand" i],[class*="chevron" i],[class*="caret" i],[class*="toggle" i],[class*="collapse" i],[class*="dropdown" i]';
    const picked=new Set();
    for(const icon of row.el.querySelectorAll(selector)){
      let el=icon.closest('button,[role=button],[aria-expanded]')||icon;
      if(el instanceof SVGElement)el=el.parentElement;
      if(!el || !row.el.contains(el) || picked.has(el) || el.closest(deny) || el.querySelector(deny) || !visible(el))continue;
      const box=el.getBoundingClientRect();
      const x=(box.left+box.right)/2,y=(box.top+box.bottom)/2;
      if(x<first.rightX+12 || right-x>115 || Math.abs(y-row.person.y)>40 ||
        box.width<9 || box.width>84 || box.height<9 || box.height>84)continue;
      if(el.matches('button') && el.form)continue;
      const exp=el.getAttribute('aria-expanded');
      if(exp!==null && exp!==String(!!row.grid)) continue;
      const label=[el.getAttribute('title'),el.getAttribute('aria-label'),el.innerText].filter(Boolean).join(' ').trim();
      if(label && !/^(?:[⌃⌄▲▼▾▴∨∧↑↓]|(?:keyboard_)?(?:arrow|expand|chevron)[_\s-]*(?:up|down|more|less)|(?:розгорнути|згорнути|показати|приховати|expand|collapse|toggle)(?:\s+(?:оцінки|результати|рядок|деталі|grades|student))?)$/iu.test(label))continue;
      const marks=Array.from(el.querySelectorAll('svg,i,use,[class*=icon]')).slice(0,8)
        .map(c=>['class','data-icon','href','xlink:href'].map(k=>c.getAttribute(k)||'').join(' ')).join(' ');
      const hint=[el.className,icon.getAttribute('class'),label,marks].join(' ');
      if(/delete|remove|close|trash|edit|settings|menu|download|options|cancel|submit|save|send|export|імпорт|видал|зберег/iu.test(hint))continue;
      const semantic=exp!==null||/arrow|expand|collapse|chevron|caret|angle[-_](?:up|down)|dropdown|розгор|згор|[⌃⌄▲▼▾▴∨∧↑↓]/iu.test(hint);
      if(!semantic)continue;
      if(!el.matches('button,[role=button],[aria-expanded]')&&getComputedStyle(el).cursor!=='pointer'&&getComputedStyle(icon).cursor!=='pointer')continue;
      picked.add(el); choices.push({el,x,y,w:box.width,h:box.height,semantic});
    }
    const disjoint=choices.filter(a=>!choices.some(b=>a!==b&&b.el.contains(a.el)));
    return disjoint.length===1?disjoint[0]:null;
  }
  const ref=findArrow(rows.find(r=>r.grid));
  if(!ref)return finish('control');
  for(const row of rows) {
    if(row.grid)continue;
    const a=findArrow(row);
    if(a && a.el.tagName===ref.el.tagName && Math.abs(a.x-ref.x)<24 &&
      Math.abs(a.w-ref.w)<14 && Math.abs(a.h-ref.h)<14 && a.semantic===ref.semantic)
      row.arrow=a.el;
  }
  result.arrows=rows.filter(r=>r.arrow).length;
  if(result.arrows+grids.length!==expected)return finish('control');
  if(action!=='step')return finish('partial');
  if(document.visibilityState!=='visible' || [...document.querySelectorAll('[role=dialog],dialog[open],[aria-modal=true]')].some(visible))
    return finish('blocked');
  const next=rows.findIndex(r=>!r.grid);
  if(next<0 || !rows[next].arrow?.isConnected || rows[next].el.contains(first.el))
    return finish('control');
  rows[next].arrow.click();
  return {...result,status:'clicked',pending:next};
}
