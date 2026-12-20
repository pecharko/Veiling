document.querySelectorAll('form[data-order-table]').forEach(form => {
  const table = document.getElementById(form.dataset.orderTable);
  let dragging = null;
  table.addEventListener('dragstart', event => {
    const row = event.target.closest('tr[draggable="true"]');
    if (!row) return;
    dragging = row.dataset.id;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', dragging);
  });
  table.addEventListener('dragover', event => {
    if (dragging && event.target.closest('tr[draggable="true"]')) event.preventDefault();
  });
  table.addEventListener('drop', event => {
    const row = event.target.closest('tr[draggable="true"]');
    if (!dragging || !row) return;
    event.preventDefault();
    form.elements.lot_id.value = dragging;
    form.elements.position.value = row.dataset.position;
    form.requestSubmit();
    dragging = null;
  });
  table.addEventListener('dragend', () => { dragging = null; });
});
