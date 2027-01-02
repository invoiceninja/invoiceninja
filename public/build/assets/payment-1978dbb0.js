import{s as m,o as u,c as y}from"./dialog-05be6357.js";import{c as g}from"./signature-dda9dd4a.js";/**
 * Invoice Ninja (https://invoiceninja.com)
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license 
 */const l=document.getElementById("payment-form"),s=e=>{var n;return!!+((n=document.querySelector(`meta[name="${e}"]`))==null?void 0:n.content)},p=document.getElementById("displaySignatureModal"),d=document.getElementById("signature-next-step");let t=[],a,o=!1,i;async function c(){if(t.length){const e=document.getElementById(t[0]);if(!await u(e,i))return;e===p&&(a!=null||(a=g(e.querySelector("canvas"),n=>d.disabled=!n)),a.resize())}else o||(o=!0,l.submit())}function r(){y(document.getElementById(t.shift())),c()}["displaySignatureModal","displayTermsModal"].forEach(e=>{m(document.getElementById(e),()=>{t=[],i==null||i.focus()})});document.querySelectorAll(".dropdown-gateway-button").forEach(e=>{e.addEventListener("click",n=>{n.preventDefault(),!(o||t.length)&&(i=e,l.elements.company_gateway_id.value=e.dataset.companyGatewayId,l.elements.payment_method_id.value=e.dataset.gatewayTypeId,t=[],s("require-invoice-signature")&&t.push("displaySignatureModal"),s("show-invoice-terms")&&t.push("displayTermsModal"),c())})});d.addEventListener("click",()=>{t[0]!=="displaySignatureModal"||!a||a.pad.isEmpty()||(l.elements.signature.value=a.pad.toDataURL(),r())});document.getElementById("clear-signature").addEventListener("click",()=>a==null?void 0:a.clear());document.getElementById("accept-terms-button").addEventListener("click",()=>{t[0]==="displayTermsModal"&&r()});
