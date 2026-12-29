import{s,o as r,c as a}from"./dialog-05be6357.js";/**
 * Invoice Ninja (https://invoiceninja.com)
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license 
 */const e=document.getElementById("reject-button"),o=document.getElementById("displayRejectModal");if(e&&o){const t=document.getElementById("approve-button");let n=!1;s(o,()=>{n||(e.disabled=!1,t&&(t.disabled=!1))}),e.addEventListener("click",()=>{n||e.disabled||(e.disabled=!0,t&&(t.disabled=!0),r(o,e))}),document.getElementById("reject-confirm-button").addEventListener("click",()=>{var d;if(n)return;n=!0;const i=document.getElementById("reject-form");i.elements.user_input.value=document.getElementById("reject_reason").value,a(o);const l=(d=window.Alpine)==null?void 0:d.store("quote_polling");l&&l.pending_transitions++,i.submit()})}
