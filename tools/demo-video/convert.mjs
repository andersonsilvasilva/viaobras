// Converte raw.webm em viaobras-demo.mp4 (H.264, 1080p), cortando os trechos de carregamento listados em segs.json
// (gravados pelo rec.mjs), e gera o pôster. Uso: node convert.mjs
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import ffmpeg from 'ffmpeg-static'
const segs = JSON.parse(fs.readFileSync('segs.json', 'utf8'))
const cut = segs.map(([a, b]) => `between(t,${a.toFixed(2)},${b.toFixed(2)})`).join('+')
const vf = `fps=30,select='not(${cut || '0'})',setpts=N/FRAME_RATE/TB,scale=1920:1080:flags=lanczos`
execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-i', 'raw.webm', '-vf', vf, '-c:v', 'libx264', '-preset', 'slow', '-crf', '27', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-an', 'viaobras-demo.mp4'], { stdio: 'inherit' })
execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-ss', process.env.POSTER_AT ?? '12', '-i', 'viaobras-demo.mp4', '-frames:v', '1', '-q:v', '3', 'viaobras-demo-poster.jpg'], { stdio: 'inherit' })
// conferência: uma montagem com um quadro a cada 4 s (procure telas em "Carregando…" ou cortes errados)
execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-i', 'viaobras-demo.mp4', '-vf', 'fps=1/4,scale=384:216,tile=6x6', '-frames:v', '1', 'sheet.jpg'], { stdio: 'inherit' })
console.log('pronto: viaobras-demo.mp4, viaobras-demo-poster.jpg e sheet.jpg (montagem para conferir)')
