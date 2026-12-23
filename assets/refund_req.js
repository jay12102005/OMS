/* Refund requests page: confirm before accepting */
document.querySelectorAll('.rq-act').forEach(f => f.addEventListener('submit', e => {
  const b = e.submitter; if (b && b.value === 'accept' && !confirm(OMS.t('js.rq_confirm', {amt: f.dataset.amt}))) e.preventDefault();
}));
