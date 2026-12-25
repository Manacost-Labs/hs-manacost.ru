// The two measured journeys: choosing from a large library and importing six new pictures. They read and import
// other cards than browser.mjs, so both may use the same article at the same time.
import {measurePicker} from './performance.mjs';
import {measureImports} from './import-performance.mjs';
import {browser,openPicker,page,report} from './suite.mjs';

try {
 await openPicker();
 await measurePicker(page);
 await measureImports(page);
 if(report.errors.length)throw new Error('Page errors: '+report.errors.join(' | '));
 console.log(JSON.stringify({ok:true,measured:['picker','imports']}));
} catch(error) {
 await page.screenshot({path:'.artifacts/api-gallery/screenshots/failure-measures.png'}).catch(()=>{});
 throw error;
} finally {await browser.close();}
