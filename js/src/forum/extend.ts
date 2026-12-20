import Routes from 'flarum/common/extenders/Routes';

export default [
  // The pages are chunks fetched on first visit, not part of every page.
  new Routes() //
    .add('rp.characters', '/characters', () => import('./components/CharactersPage'))
    .add('rp.deck', '/roleplay/deck', () => import('./components/DeckPage')),
];
