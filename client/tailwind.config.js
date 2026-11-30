/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{js,ts,jsx,tsx}'],
  theme: {
    // Fully custom scale, not extended - this design's spacing/type values
    // are specific pixel figures from the handoff, not a generic 4/8pt scale.
    colors: {
      transparent: 'transparent',
      current: 'currentColor',
      white: '#ffffff',

      'app-bg': '#E8E3D9',
      // Was #FBF8F1 (ivory) - moved to plain white as the card/content
      // surface, approved via a side-by-side mockup comparing it against
      // the app's own identity and a fuller "Clio" direction (see the
      // "Cases list: density comparison" design artifact). hairline and
      // row-hover are cooled slightly to still read correctly against
      // white rather than ivory.
      sheet: '#FFFFFF',
      'sheet-alt': '#F9F5EC',
      band: '#F0EADE',
      'band-alt': '#F4EFE5',
      'row-hover': '#FAFAF8',

      ink: '#17150E',
      'ink-2': '#3C382F',
      'ink-3': '#5A544A',
      muted: '#6B6455',
      'muted-2': '#777163',
      'muted-3': '#7A705E',

      hairline: '#E7E4DC',
      rule: '#CFC8BA',
      'timeline-dot': '#B3AB99',

      red: '#A5121C',
      'red-hover': '#7C0D14',
      'red-bg': '#F5E4E3',
      green: '#2F6B4F',
      'green-bg': '#E6EEE9',
      amber: '#8A5A12',
      'amber-bg': '#F3E7D4',

      'nav-bg': '#1C1A15',
      'nav-bg-active': '#26231C',
      'nav-border': '#302C24',
      'nav-text': '#C6BFB1',
      'nav-text-active': '#F5F1E8',
      'nav-muted': '#8B8376',
      'nav-count': '#898272',
      'nav-count-active': '#A79F90',
    },
    fontFamily: {
      sans: ['"IBM Plex Sans"', 'system-ui', 'sans-serif'],
      mono: ['"IBM Plex Mono"', 'monospace'],
    },
    // Enlarged Nov 2026 for readability: 13px floor, 11 steps (was 9-27px
    // in 20 steps). Don't reintroduce sub-13px sizes.
    fontSize: {
      13: '13px',
      14: '14px',
      15: '15px',
      16: '16px',
      17: '17px',
      18: '18px',
      19: '19px',
      20: '20px',
      22: '22px',
      24: '24px',
      28: '28px',
    },
    spacing: {
      0: '0px',
      px: '1px',
      2: '2px',
      3: '3px',
      4: '4px',
      5: '5px',
      6: '6px',
      7: '7px',
      8: '8px',
      9: '9px',
      10: '10px',
      12: '12px',
      13: '13px',
      14: '14px',
      15: '15px',
      16: '16px',
      18: '18px',
      19: '19px',
      20: '20px',
      22: '22px',
      24: '24px',
      26: '26px',
      28: '28px',
      30: '30px',
      31: '31px',
      34: '34px',
      54: '54px',
      60: '60px',
      62: '62px',
      226: '226px',
      258: '258px',
    },
    extend: {
      borderRadius: { none: '0' },
      boxShadow: { none: 'none' },
    },
  },
  plugins: [],
};
