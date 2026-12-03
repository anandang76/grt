import { post } from './api';

export const runBacktest = (payload) => post('/backtest/run', payload);
