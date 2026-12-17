{{-- The look of the staff card windows. --}}
<style>
  :root { --red: #ba052b; --ink: #1a1f29; --muted: #6e7582; --border: #e6e8ed; --blush: #fff0f2; --green: #0f754f; }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 22px; background: #f7f7fa; color: var(--ink); font: 15px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
  main { max-width: 520px; margin: 0 auto; }
  h1 { font-size: 24px; line-height: 1.2; margin: 0 0 6px; }
  h2 { font-size: 17px; margin: 0 0 4px; }
  p { margin: 0 0 14px; color: var(--muted); }
  .panel { background: #fff; border: 1px solid var(--border); border-radius: 16px; padding: 18px; margin-top: 16px; }
  label { display: block; font-size: 13px; font-weight: 600; color: var(--muted); margin: 12px 0 6px; }
  input[type=text] { width: 100%; padding: 11px 12px; border: 1px solid var(--border); border-radius: 10px; font: inherit; color: var(--ink); background: #fff; }
  input[type=text]:focus { outline: 2px solid var(--red); outline-offset: 1px; }
  button { width: 100%; min-height: 46px; margin-top: 16px; border: 0; border-radius: 12px; background: var(--red); color: #fff; font: 600 15px/1 inherit; cursor: pointer; }
  button[disabled] { opacity: .55; cursor: default; }
  button.quiet { background: #fff; color: var(--red); border: 1px solid var(--red); }
  .notice { border-radius: 12px; padding: 12px 14px; margin-top: 14px; font-weight: 600; overflow-wrap: anywhere; }
  .notice.ok { background: #e9f6f0; color: var(--green); }
  .notice.bad { background: var(--blush); color: var(--red); }
  .on-file { font-weight: 600; }
  .small { font-size: 13px; margin: 12px 0 0; }
  #card-container { min-height: 90px; margin-top: 4px; }
</style>
