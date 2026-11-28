import Extend from 'flarum/common/extenders';
import StatsPage from './StatsPage';

export const extend = [new Extend.Admin().page(StatsPage)];
