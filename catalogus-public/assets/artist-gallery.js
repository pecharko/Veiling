(() => {
  const firstRow = document.querySelector('.artist-brochure-gallery-row');
  if (!firstRow) return;

  const images = Array.from(firstRow.querySelectorAll('img'));
  const desktop = window.matchMedia('(min-width: 701px)');
  const secondRow = document.createElement('div');
  secondRow.className = firstRow.className;

  function sizeRow(row, ratios) {
    const total = ratios.reduce((sum, ratio) => sum + ratio, 0);
    row.style.setProperty('--artwork-columns', ratios.map(ratio => `minmax(0, ${ratio}fr)`).join(' '));
    row.style.setProperty('--artwork-row-width', `calc(${440 * total}px + ${ratios.length - 1} * var(--artwork-gap))`);
  }

  function arrange() {
    if (!desktop.matches || images.some(image => !image.naturalWidth || !image.naturalHeight)) return;

    const ratios = images.map(image => image.naturalWidth / image.naturalHeight);
    // Give unusually wide works more room while preserving their reading order.
    if (ratios.length === 3 && ratios.reduce((sum, ratio) => sum + ratio, 0) > 4.25) {
      const split = ratios[0] >= ratios[2] ? 1 : 2;
      if (!secondRow.isConnected) {
        secondRow.append(...images.slice(split));
        firstRow.after(secondRow);
      }
      sizeRow(firstRow, ratios.slice(0, split));
      sizeRow(secondRow, ratios.slice(split));
      return;
    }
    sizeRow(firstRow, ratios);
  }

  images.forEach(image => image.addEventListener('load', arrange));
  desktop.addEventListener('change', arrange);
  arrange();
})();
