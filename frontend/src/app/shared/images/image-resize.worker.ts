/// <reference lib="webworker" />
import { resizeImage } from './image-resize';
import { failureReply } from './resize-reply';

addEventListener('message', async ({ data }: MessageEvent<{ id: number; file: Blob }>) => {
  try {
    const { image, thumb } = await resizeImage(data.file);
    postMessage({ id: data.id, ok: true, image, thumb });
  } catch (e) {
    postMessage(failureReply(data.id, e));
  }
});
