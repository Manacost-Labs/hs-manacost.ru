const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync('wordpress/mu-plugins/plausible-analytics/covers.js', 'utf8');

function fixture() {
    const origin = 'https://hs-manacost.ru';
    const tracker = {dataset: {domain:'hs-manacost.ru', api:origin+'/mca/event'}};
    const events = {}, requests = [], timers = new Map(), links = [];
    let now = 0, id = 0, io, mutation;
    function addEventListener(name, fn) {events[name]=fn;}
    function removeEventListener(name, fn) {if(events[name]===fn) delete events[name];}
    const document = {visibilityState:'visible', hasFocus:()=>true, addEventListener,
        querySelector:()=>tracker, querySelectorAll:()=>links,
        getElementById:()=>({textContent:JSON.stringify({[origin+'/test/']:[23,42]})})};
    function add(kind = '.hs-sf-row') {
        const card = {isConnected:true, dataset:{}, matches:s=>s===kind, closest:()=>null};
        const link = {nodeType:1, isConnected:true, origin, href:origin+'/test/', dataset:{},
            closest:s=>s.includes('[href]')?link:card, hasAttribute:()=>false, matches:()=>true,
            querySelector:()=>null, querySelectorAll:()=>[]};
        links.push(link);
        mutation([{removedNodes:[],addedNodes:[link]}]);
        return {card,link};
    }
    function fetch(url, options) {
        assert.equal(url,tracker.dataset.api);
        assert.equal(options.credentials,'omit');
        assert.equal(options.referrerPolicy,'no-referrer');
        assert.equal(options.keepalive,true);
        requests.push(JSON.parse(options.body));
        return Promise.resolve();
    }
    class IntersectionObserver {
        constructor(fn) {io=fn;}
        observe() {} unobserve() {} disconnect() {} takeRecords(){return [];}
    }
    const context = {window:{fetch,addEventListener,removeEventListener,IntersectionObserver},document,fetch,IntersectionObserver,
        navigator:{},localStorage:{getItem:()=>null},location:{origin,hostname:tracker.dataset.domain,pathname:'/',search:'?secret=1'},
        MutationObserver:class {constructor(fn){mutation=fn;} observe(){}},
        setTimeout(fn,delay){timers.set(++id,{fn,at:now+delay});return id;},clearTimeout(k){timers.delete(k);}};
    vm.runInNewContext(source,context);
    return {add,events,requests,document,
        // A reader's first trusted input releases cover events.
        engage(type='pointerdown') {events[type]({type,isTrusted:true});},
        remove({card,link}) {
            card.isConnected=link.isConnected=false;
            links.splice(links.indexOf(link),1);
            mutation([{removedNodes:[link],addedNodes:[]}]);
        },
        see(target,intersectionRatio){io([{target,isIntersecting:true,intersectionRatio}]);},
        tick(ms){now+=ms;for(const [k,v] of timers) if(v.at<=now){timers.delete(k);v.fn();}}};
}

test('50% continuously for 1s, reset on hiding or falling below threshold',()=>{
    const f=fixture(), {card}=f.add();
    f.engage();
    f.see(card,.5); f.tick(999); f.see(card,.49); f.tick(500);
    f.see(card,.8); f.tick(800); f.document.visibilityState='hidden'; f.events.visibilitychange(); f.tick(1200);
    f.document.visibilityState='visible'; f.events.visibilitychange(); f.see(card,.5); f.tick(999);
    assert.equal(f.requests.length,0);
    f.tick(1); f.see(card,1); f.tick(1000);
    assert.deepEqual(f.requests,[{n:'cover_impression',d:'hs-manacost.ru',u:'https://hs-manacost.ru/',p:{article_id:'23',cover_id:'42',placement:'feed_list'}}]);
});

test('early Ctrl or middle click counts both exactly once, title and cancelled clicks excluded',()=>{
    for(const [type,button] of [['click',0],['auxclick',1]]){
        const f=fixture(), {card,link}=f.add('.td-big-grid-flex-post');
        f.see(card,1); f.tick(200);
        f.events.click({type:'click',isTrusted:true,target:{closest:()=>null},button:0});
        f.events.auxclick({type:'auxclick',isTrusted:true,target:link,button:2});
        f.events.click({type:'click',isTrusted:true,target:link,button:0,defaultPrevented:true});
        assert.equal(f.requests.length,0);
        for(let i=0;i<2;i++)f.events[type]({type,isTrusted:true,target:link,button,ctrlKey:true});
        f.tick(1600);
        assert.deepEqual(f.requests.map(r=>r.n),['cover_impression','cover_click']);
        assert.deepEqual(f.requests[0].p,f.requests[1].p);
        assert.equal(f.requests[0].p.placement,'home_featured');
    }
});

test('new archive cards have independent counters, missing images are skipped',()=>{
    const f=fixture();
    for(const id of ['75','76','0']) {
        const {link}=f.add('.hs-cat-row');
        link.dataset={articleId:'99',coverId:id};
        f.events.click({type:'click',isTrusted:true,target:link,button:0});
    }
    assert.deepEqual(f.requests.map(r=>r.p.cover_id),['75','75','76','76']);
});

test('feed replacement preserves event flags but not a partial visibility interval',()=>{
    const f=fixture();
    const click=item=>f.events.click({type:'click',isTrusted:true,target:item.link,button:0,ctrlKey:true});
    let item=f.add();
    f.see(item.card,.6); f.tick(700); f.remove(item);
    item=f.add(); f.see(item.card,.6); f.tick(700);
    assert.equal(f.requests.length,0);
    f.tick(300); f.remove(item);
    item=f.add(); click(item); f.remove(item);
    item=f.add(); f.see(item.card,.6); f.tick(1100); click(item);
    assert.deepEqual(f.requests.map(r=>r.n),['cover_impression','cover_click']);
    const duplicate=f.add();
    click(duplicate); click(f.add('.hs-sf-card'));
    f.remove(item); click(f.add());
    assert.deepEqual(f.requests.map(r=>r.p.placement),['feed_list','feed_list','feed_list','feed_list','feed_featured','feed_featured']);
});

test('a listing rendered without input sends nothing, even with a scripted click',()=>{
    const f=fixture(), first=f.add(), second=f.add('.hs-sf-card');
    f.see(first.card,1); f.see(second.card,1); f.tick(1000);
    f.events.pointerdown({type:'pointerdown',isTrusted:false});
    f.events.keydown({type:'keydown',isTrusted:false});
    f.events.click({type:'click',isTrusted:false,target:first.link,button:0});
    f.events.pagehide(); f.tick(5000);
    assert.equal(f.requests.length,0);
});

test('scripted clicks never count, before or after a reader arrives',()=>{
    for(const type of ['click','auxclick']){
        const button=type==='click'?0:1;
        const f=fixture(), seen=f.add(), unseen=f.add('.hs-sf-card');
        const scripted=link=>f.events[type]({type,isTrusted:false,target:link,button});
        f.see(seen.card,1); f.tick(1000);
        scripted(unseen.link);
        f.engage('wheel');
        scripted(unseen.link);
        assert.deepEqual(f.requests.map(r=>[r.n,r.p.placement]),[['cover_impression','feed_list']],type);
        f.events[type]({type,isTrusted:true,target:unseen.link,button});
        assert.deepEqual(f.requests.map(r=>[r.n,r.p.placement]),[
            ['cover_impression','feed_list'],['cover_impression','feed_featured'],['cover_click','feed_featured']],type);
    }
});

test('the first trusted input releases waiting covers once, later covers go directly',()=>{
    for(const type of ['pointerdown','pointermove','touchstart','wheel','keydown']){
        const f=fixture(), first=f.add(), second=f.add('.hs-sf-card');
        f.see(first.card,1); f.see(second.card,1); f.tick(1000);
        assert.equal(f.requests.length,0);
        f.engage(type);
        assert.deepEqual(f.requests.map(r=>r.p.placement),['feed_list','feed_featured'],type);
        for(const name of ['pointerdown','pointermove','touchstart','wheel','keydown']) assert.equal(f.events[name],undefined,'input listeners are removed');
        const third=f.add('.td-big-grid-flex-post');
        f.see(third.card,1); f.tick(1000);
        assert.deepEqual(f.requests.map(r=>r.p.placement),['feed_list','feed_featured','home_featured']);
        assert.equal(f.requests.every(r=>r.n==='cover_impression'&&r.u==='https://hs-manacost.ru/'),true);
    }
});

test('a click without earlier input counts waiting covers before its own pair',()=>{
    const f=fixture(), seen=f.add(), clicked=f.add('.td-big-grid-flex-post');
    f.see(seen.card,1); f.tick(1000);
    f.events.click({type:'click',isTrusted:true,target:clicked.link,button:0});
    assert.deepEqual(f.requests.map(r=>[r.n,r.p.placement]),[
        ['cover_impression','feed_list'],['cover_impression','home_featured'],['cover_click','home_featured']]);
});

test('returning to a page keeps waiting covers and does not count them twice',()=>{
    const f=fixture(), {card}=f.add();
    f.see(card,1); f.tick(1000);
    f.events.pagehide(); f.events.pageshow();
    f.see(card,1); f.tick(1000);
    f.engage('touchstart');
    f.see(card,1); f.tick(1000);
    assert.deepEqual(f.requests.map(r=>r.n),['cover_impression']);
});
