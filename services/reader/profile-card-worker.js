import { renderProfileCard } from './profile-card.js';
import sharp from 'sharp';

// Short-lived process: no libvips operation cache and a single worker thread,
// which keeps its native memory small.
sharp.cache(false);
sharp.concurrency(1);

// Child process that draws share cards, so native image memory is returned to
// the system when it exits instead of staying in the reader service.
process.on('message', async ({ id, card } = {}) => {
  try {
    const bytes = await renderProfileCard({ ...card, avatar: card?.avatar ? Buffer.from(card.avatar) : null });
    process.send({ id, bytes });
  } catch (error) {
    process.send({ id, error: String(error?.message ?? error).slice(0, 200) });
  }
});
process.on('disconnect', () => process.exit(0));
