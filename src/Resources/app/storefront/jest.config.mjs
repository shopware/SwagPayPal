export default {
    // Node brings `Response`, which jsdom lacks
    testEnvironment: 'node',

    testMatch: [
        '<rootDir>/src/**/*.spec.ts',
    ],

    transform: {
        '\\.ts$': ['babel-jest', {
            presets: ['@babel/preset-typescript'],
            plugins: ['@babel/plugin-transform-modules-commonjs'],
        }],
    },
};
