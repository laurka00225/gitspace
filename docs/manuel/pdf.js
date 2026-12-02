// Génère « Manuel utilisateur SysHelpdesk.pdf » à partir de manuel.html (Edge sans interface).
// La couverture est imprimée sans en-tête ni pied de page, puis fusionnée avec le corps (pdf-lib).
// Usage : node pdf.js <chemin playwright-core>
const { chromium } = require(process.argv[2]);
const { PDFDocument } = require('pdf-lib');
const fs = require('fs');
const path = require('path');

(async () => {
  const browser = await chromium.launch({ executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true });
  const page = await browser.newPage();
  const url = 'file:///' + path.join(__dirname, 'manuel.html').replace(/\\/g, '/');
  const style = 'font-family:Segoe UI,Arial;font-size:7.5pt;color:#5d6b61;width:100%;padding:0 17mm;display:flex;justify-content:space-between;';

  // 1. Couverture seule
  await page.goto(url);
  await page.waitForLoadState('networkidle');
  await page.addStyleTag({ content: 'section.chapitre{display:none!important} @page{margin:0!important}' });
  const cover = await page.pdf({ format: 'A4', printBackground: true, margin: { top: 0, bottom: 0, left: 0, right: 0 }, pageRanges: '1' });

  // 2. Corps (sommaire et chapitres) avec en-tête et numéros de page
  await page.goto(url);
  await page.waitForLoadState('networkidle');
  await page.addStyleTag({ content: '.cover{display:none!important} section.sommaire{break-before:auto!important}' });
  const body = await page.pdf({
    format: 'A4', printBackground: true, displayHeaderFooter: true, preferCSSPageSize: true,
    headerTemplate: `<div style="${style}"><span>SysHelpdesk — Manuel utilisateur</span><span>DGTCP · Service Système</span></div>`,
    footerTemplate: `<div style="${style}"><span>Version 2.0 — décembre 2026</span><span>Page <span class="pageNumber"></span> / <span class="totalPages"></span></span></div>`,
  });
  await browser.close();

  const out = await PDFDocument.create();
  for (const bytes of [cover, body]) {
    const src = await PDFDocument.load(bytes);
    (await out.copyPages(src, src.getPageIndices())).forEach((p) => out.addPage(p));
  }
  out.setTitle('Manuel utilisateur SysHelpdesk');
  out.setAuthor('DGTCP — Direction des Systèmes d\'Information, Service Système');
  out.setSubject('Gestion des incidents et des demandes adressés au Service Système');
  out.setLanguage('fr-FR');
  fs.writeFileSync(path.join(__dirname, 'Manuel utilisateur SysHelpdesk.pdf'), await out.save());
  console.log('ok', out.getPageCount(), 'pages');
})().catch((e) => { console.error(e); process.exit(1); });
