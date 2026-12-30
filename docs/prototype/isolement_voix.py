"""Prototype (not used by the plugin): start of the singing from the isolated voice.

Vocal isolation with the UVR-MDX-NET-Voc_FT model (ONNX, 64 MB), numpy + onnxruntime only (no
PyTorch). The audio is processed in 5.8 s chunks and the processing stops as soon as the singing is
confirmed: the voice above -35 dBFS, then present in at least 60 % of the next 2 seconds.

    pip install numpy onnxruntime
    # model: UVR-MDX-NET-Voc_FT.onnx (TRvlvr/model_repo releases on GitHub, used by audio-separator)
    python3 isolement_voix.py "titre.mp3" 75 [threads] [model.onnx]

See ../isolement-de-la-voix.md.
"""
import sys, subprocess, time, resource, numpy as np, onnxruntime as ort
N_FFT, HOP, DIM_F, DIM_T, COMP = 7680, 1024, 3072, 256, 1.021
CHUNK = HOP * (DIM_T - 1); TRIM = N_FFT // 2; GEN = CHUNK - 2 * TRIM
WIN = (0.5 - 0.5 * np.cos(2 * np.pi * np.arange(N_FFT) / N_FFT)).astype(np.float32)
def stft(x):  # x: (2, CHUNK) -> (4, DIM_F, DIM_T)
    p = np.pad(x, ((0, 0), (N_FFT // 2, N_FFT // 2)), mode='reflect')
    idx = np.arange(DIM_T)[:, None] * HOP + np.arange(N_FFT)[None, :]
    spec = np.fft.rfft(p[:, idx] * WIN, axis=-1).transpose(0, 2, 1)[:, :DIM_F, :]  # (2, F, T)
    return np.stack([spec[0].real, spec[0].imag, spec[1].real, spec[1].imag]).astype(np.float32)
def istft(s):  # (4, DIM_F, DIM_T) -> (2, CHUNK)
    full = np.zeros((2, N_FFT // 2 + 1, DIM_T), np.complex64)
    full[0, :DIM_F] = s[0] + 1j * s[1]; full[1, :DIM_F] = s[2] + 1j * s[3]
    frames = np.fft.irfft(full.transpose(0, 2, 1), n=N_FFT, axis=-1) * WIN  # (2, T, N_FFT)
    out = np.zeros((2, CHUNK + N_FFT), np.float32); norm = np.zeros(CHUNK + N_FFT, np.float32)
    for t in range(DIM_T):
        out[:, t * HOP:t * HOP + N_FFT] += frames[:, t]; norm[t * HOP:t * HOP + N_FFT] += WIN ** 2
    out = out / np.maximum(norm, 1e-8)
    return out[:, N_FFT // 2:N_FFT // 2 + CHUNK]
def onset(v):
    w = 4410; k = len(v) // w
    db = 20 * np.log10(np.sqrt((v[:k * w].reshape(k, w) ** 2).mean(1)) + 1e-7)
    for i in range(k):
        if db[i] > -35:
            nxt = db[i:i + 20]
            if len(nxt) < 20: return 'pending'
            if (nxt > -35).mean() >= 0.6: return i / 10
    return None
def vocals(mix, session):  # mix: (2, n) at 44.1 kHz; stops once the singing start is known
    n = mix.shape[1]; pad = GEN - n % GEN
    x = np.pad(mix, ((0, 0), (TRIM, TRIM + pad)))
    out = []
    for i in range(0, n + pad, GEN):
        spec = stft(x[:, i:i + CHUNK])[None]
        res = session.run(None, {'input': spec})[0][0]
        out.append(istft(res)[:, TRIM:TRIM + GEN])
        o = onset(np.concatenate(out, axis=1).mean(0) * COMP)
        if o not in (None, 'pending'): return o, len(out)
    o = onset(np.concatenate(out, axis=1)[:, :n].mean(0) * COMP)
    return (None if o == 'pending' else o), len(out)
if __name__ == '__main__':
    f, seconds = sys.argv[1], float(sys.argv[2])
    t0 = time.time()
    raw = subprocess.run(['ffmpeg', '-v', 'error', '-i', f, '-t', str(seconds), '-ac', '2', '-ar', '44100', '-f', 'f32le', '-'], capture_output=True).stdout
    mix = np.frombuffer(raw, np.float32).reshape(-1, 2).T.copy()
    opts = ort.SessionOptions(); opts.intra_op_num_threads = int(sys.argv[3]) if len(sys.argv) > 3 else 0
    opts.enable_cpu_mem_arena = False; opts.enable_mem_pattern = False
    opts.graph_optimization_level = ort.GraphOptimizationLevel.ORT_ENABLE_ALL
    sess = ort.InferenceSession(sys.argv[4] if len(sys.argv) > 4 else 'UVR-MDX-NET-Voc_FT.onnx', opts, providers=['CPUExecutionProvider'])
    on, chunks = vocals(mix, sess)
    print(f"{f}: chant à {on} s | {chunks} tranche(s) de 5,8 s | {time.time() - t0:.1f} s de calcul, mémoire max {resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024:.0f} Mo")
