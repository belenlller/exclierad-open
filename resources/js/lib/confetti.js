// Confeti ligero en canvas (sin dependencias) para celebrar logros del Hospital Escuela.
// Uso: import { confettiBurst } from '@/lib/confetti'; confettiBurst();
export function confettiBurst({ duration = 2200, particles = 160 } = {}) {
  if (typeof window === 'undefined') return;
  const canvas = document.createElement('canvas');
  canvas.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:9999';
  canvas.width = window.innerWidth;
  canvas.height = window.innerHeight;
  document.body.appendChild(canvas);
  const ctx = canvas.getContext('2d');

  const colors = ['#2b4e84', '#3f6db0', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#eab308'];
  const cx = canvas.width / 2;
  const parts = Array.from({ length: particles }, () => {
    const angle = Math.random() * Math.PI - Math.PI; // hacia arriba/lados
    const speed = 6 + Math.random() * 9;
    return {
      x: cx + (Math.random() - 0.5) * 220,
      y: canvas.height * 0.28 + (Math.random() - 0.5) * 60,
      vx: Math.cos(angle) * speed,
      vy: Math.sin(angle) * speed - 4,
      size: 5 + Math.random() * 7,
      color: colors[(Math.random() * colors.length) | 0],
      rot: Math.random() * Math.PI,
      vr: (Math.random() - 0.5) * 0.3,
      life: 1,
    };
  });

  const start = performance.now();
  function frame(now) {
    const t = now - start;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    parts.forEach((p) => {
      p.vy += 0.22;        // gravedad
      p.vx *= 0.99;
      p.x += p.vx;
      p.y += p.vy;
      p.rot += p.vr;
      p.life = Math.max(0, 1 - t / duration);
      ctx.save();
      ctx.globalAlpha = p.life;
      ctx.translate(p.x, p.y);
      ctx.rotate(p.rot);
      ctx.fillStyle = p.color;
      ctx.fillRect(-p.size / 2, -p.size / 2, p.size, p.size * 0.6);
      ctx.restore();
    });
    if (t < duration) {
      requestAnimationFrame(frame);
    } else {
      canvas.remove();
    }
  }
  requestAnimationFrame(frame);
}
