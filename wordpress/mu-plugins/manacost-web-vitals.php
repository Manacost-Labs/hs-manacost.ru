<?php
/**
 * Plugin Name: Manacost Web Vitals
 * Description: Adds sampled, privacy-safe Core Web Vitals events to the existing Plausible tracker.
 * Version: 1.0.0
 * Author: Manacost
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Coordinates production-only Web Vitals measurement. */
final class Manacost_Web_Vitals {
	/** Registers the tracker guard and the RUM script. */
	public static function boot(): void {
		add_action( 'wp_loaded', array( __CLASS__, 'disable_staging_tracker' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'render' ), 21 );
	}

	/** Keeps the existing Plausible tracker inert outside production. */
	public static function disable_staging_tracker(): void {
		if ( self::tracking_allowed() ) {
			return;
		}

		remove_action( 'wp_head', array( 'Manacost_Plausible_Analytics', 'render_tracker' ), 20 );
	}

	/** Renders sampled aggregate metric observers without persistent identifiers. */
	public static function render(): void {
		if (
			is_admin()
			|| ! self::tracking_allowed()
			|| ( defined( 'MANACOST_WEB_VITALS_ENABLED' ) && ! MANACOST_WEB_VITALS_ENABLED )
		) {
			return;
		}
		?>
<script id="manacost-web-vitals">
(function(){
if(!('PerformanceObserver' in window)||Math.random()>0.05)return;
function start(){
if(document.visibilityState==='hidden')return;
var nav=performance.getEntriesByType('navigation')[0]||{},activation=nav.activationStart||0;
var isDeck=window.location&&/^\/deck\/[^/]/.test(window.location.pathname);
var values={LCP:null,CLS:null,INP:null},sent=false,lcp;
var flush=[],firstShift=0,lastShift=0,score=0,slowest=[];
function observe(options,read){
	try{
		var observer=new PerformanceObserver(function(list){list.getEntries().forEach(read);});
		observer.observe(options);
		if(options.type==='layout-shift'&&PerformanceObserver.supportedEntryTypes&&PerformanceObserver.supportedEntryTypes.includes('layout-shift'))values.CLS=0;
		flush.push(function(){observer.takeRecords().forEach(read);observer.disconnect();});
	}catch(error){}
}
observe({type:'largest-contentful-paint',buffered:true},function(entry){
	// The element may already be detached by the time the tab is hidden.
	if(isDeck)lcp={type:elementType(entry),url:entry.url,startTime:entry.startTime};
	values.LCP=Math.round(Math.max(0,entry.startTime-activation));
});
observe({type:'layout-shift',buffered:true},function(entry){
	if(entry.hadRecentInput||entry.startTime<activation)return;
	if(!score||entry.startTime-lastShift>=1000||entry.startTime-firstShift>=5000){
		firstShift=entry.startTime;
		score=0;
	}
	lastShift=entry.startTime;
	score+=entry.value;
	values.CLS=Math.max(values.CLS,score);
});
// Keep only the longest event per interaction in a bounded top ten.
observe({type:'event',buffered:true,durationThreshold:16},function(entry){
	if(!entry.interactionId)return;
	var match=slowest.find(function(item){return item.id===entry.interactionId;});
	if(match)match.duration=Math.max(match.duration,entry.duration);
	else slowest.push({id:entry.interactionId,duration:entry.duration});
	slowest.sort(function(a,b){return b.duration-a.duration;});
	if(slowest.length>10)slowest.pop();
});
function rating(name,value){if(name==='LCP')return value<=2500?'good':value<=4000?'needs-improvement':'poor';if(name==='INP')return value<=200?'good':value<=500?'needs-improvement':'poor';return value<=0.1?'good':value<=0.25?'needs-improvement':'poor';}
function bucket(name,value){if(name==='CLS')return value<=0.05?'0-0.05':value<=0.1?'0.05-0.1':value<=0.25?'0.1-0.25':'0.25+';if(name==='INP')return value<=100?'0-100ms':value<=200?'100-200ms':value<=500?'200-500ms':'500ms+';return value<=1000?'0-1s':value<=2500?'1-2.5s':value<=4000?'2.5-4s':value<=8000?'4-8s':'8s+';}
function phaseBucket(ms){
	return ms===0?'0ms':ms<=250?'0-250ms':ms<=500?'250-500ms':ms<=1000?'500-1000ms':ms<=2500?'1000-2500ms':'2500ms+';
}
function elementType(entry){
	var tag=entry.element&&entry.element.tagName;
	if(tag==='IMG'||tag==='image')return 'image';
	if(tag==='VIDEO')return 'video';
	if(!tag)return 'unknown';
	if(entry.url)return 'background';
	if(!entry.loadTime && /^(H[1-6]|P|DIV|SPAN|A|LI|TD|SECTION|ARTICLE|MAIN|BLOCKQUOTE)$/.test(tag))return 'text';
	return 'unknown';
}
function deckAttribution(props){
	props.lcp_element=lcp.type;
	props.lcp_phase='unknown';
	if(!(nav.responseStart>0)||nav.responseStart>lcp.startTime)return;
	// Clip overlapping preloads and prerenders to the visible part of each phase.
	var firstByte=Math.max(activation,nav.responseStart),start=firstByte,end=firstByte;
	props.ttfb_bucket=phaseBucket(firstByte-activation);
	if(lcp.url){
		// The URL is only a local lookup key. Never send it or guess between repeated requests.
		var matches;
		try{matches=performance.getEntriesByName(lcp.url,'resource');}catch(error){return;}
		if(matches.length!==1)return;
		var resource=matches[0],requested=resource.requestStart||resource.startTime;
		if(!(requested>=0&&resource.responseEnd>=requested&&resource.responseEnd<=lcp.startTime))return;
		start=Math.max(firstByte,requested);
		end=Math.max(firstByte,resource.responseEnd);
	}else if(props.lcp_element!=='text')return;
	var phases={ttfb:firstByte-activation,load_delay:start-firstByte,load_duration:end-start,render_delay:lcp.startTime-end};
	var longest=0;
	Object.keys(phases).forEach(function(key){
		var duration=phases[key];
		props[key+'_bucket']=phaseBucket(duration);
		if(duration>longest){longest=duration;props.lcp_phase=key;}
	});
}
function send(){
	if(sent)return;
	sent=true;
	flush.forEach(function(drain){drain();});
	if(slowest.length){
		var rank=Math.floor((performance.interactionCount||0)/50);
		values.INP=Math.round(slowest[Math.min(rank,slowest.length-1)].duration);
	}
	var navigationType=activation>0?'prerender':['navigate','reload','back_forward'].includes(nav.type)?nav.type:'unknown';
	window.plausible=window.plausible||function(){(window.plausible.q=window.plausible.q||[]).push(arguments);};
	Object.keys(values).forEach(function(name){
		var value=values[name];
		if(value===null)return;
		var props={metric:name,rating:rating(name,value),value_bucket:bucket(name,value),navigation_type:navigationType};
		if(name==='LCP'&&lcp)deckAttribution(props);
		window.plausible('Web Vital',{props:props});
	});
}
window.addEventListener('pagehide',send,{once:true});
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')send();});
}
// A prerendered page measures from the moment it is shown and reports nothing if it never is.
if(document.prerendering){document.addEventListener('prerenderingchange',start,{once:true});}else{start();}
})();
</script>
		<?php
	}

	/** Returns whether the request belongs to an approved production host. */
	private static function tracking_allowed(): bool {
		if ( function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return in_array( $host, array( 'hs-manacost.ru', 'www.hs-manacost.ru', 'hs-manacost.com', 'www.hs-manacost.com' ), true );
	}
}

Manacost_Web_Vitals::boot();
