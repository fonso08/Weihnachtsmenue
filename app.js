'use strict';

const deadlineEl = document.querySelector('[data-deadline]');
if (deadlineEl) {
  const end = Number(deadlineEl.dataset.deadline) * 1000;
  const serverStart = Number(deadlineEl.dataset.serverTime) * 1000;
  const localStart = performance.now();
  const output = document.getElementById('remaining');
  let refreshed = false;
  function tick() {
    const milliseconds = end - (serverStart + performance.now() - localStart);
    if (milliseconds <= 0) {
      output.textContent = 'Gleich geht’s weiter …';
      if (!refreshed) {
        refreshed = true;
        window.setTimeout(() => location.reload(), 1200);
      }
      return;
    }
    const minutes = Math.ceil(milliseconds / 60000);
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor(minutes % 1440 / 60);
    const min = minutes % 60;
    output.textContent = (days ? days + ' T · ' : '') + hours + ' Std · ' + min + ' Min';
  }
  tick();
  setInterval(tick, 1000);
  document.addEventListener('visibilitychange', tick);
}
