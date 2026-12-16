/** Hand the chosen files back to whoever opened the picker. Returns false when there is no opener to talk to. */
export function returnPick(cfg, files, win = window) {
  const opener = win.opener;
  if (!opener || opener.closed) return false;
  if (cfg.ckFuncNum != null) {
    // CKEditor 4 file browser contract: one URL per call.
    opener.CKEDITOR.tools.callFunction(cfg.ckFuncNum, files[0].url);
  } else {
    opener.postMessage({ source: 'apexfinder', files }, win.location.origin);
  }
  win.close();
  return true;
}
