// iPhone и iPad; iPad с iPadOS 13 представляется Mac — его выдают касания.
export const IOS = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
