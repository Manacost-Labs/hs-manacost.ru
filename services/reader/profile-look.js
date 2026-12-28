/**
 * Covers and avatar frames readers can pick for a profile. The files live in
 * wordpress/mu-plugins/hs-manacost-reader/{covers,frames}; the service stores
 * only the key. Keep both lists equal to profile-look.php (a test compares them).
 */
export const PROFILE_COVERS = Object.freeze([
  'diablo', 'metal-deathwing', 'mecha-cthun', 'ragnaros', 'brukan', 'sinestra', 'patches', 'uther', 'finley',
  'mecha-krush', 'hakkar', 'yogg-saron', 'xuen', 'sargeras', 'nzoth', 'celestial-dragon', 'ice-fairy', 'tyrande',
  'talanji', 'illidan', 'aranna', 'metal-king', 'arfas', 'jailer',
]);

export const PROFILE_FRAMES = Object.freeze([
  'legend', 'light', 'fire', 'fel', 'frost', 'storm', 'arcane', 'void', 'iron', 'gears', 'wreath', 'winter',
]);

const known = (list, value) => (list.includes(value) ? value : null);

/** A stored key that left the list reads as "not chosen". */
export const profileLook = row => ({ cover: known(PROFILE_COVERS, row.cover), frame: known(PROFILE_FRAMES, row.frame) });

export const isProfileLook = ({ cover, frame }) => (cover === null || PROFILE_COVERS.includes(cover)) && (frame === null || PROFILE_FRAMES.includes(frame));
