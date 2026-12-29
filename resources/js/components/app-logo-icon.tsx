import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 36 36"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
        >
            <rect
                x="5"
                y="6"
                width="6.5"
                height="24"
                rx="3.25"
                fill="currentColor"
            />
            <rect
                x="24.5"
                y="6"
                width="6.5"
                height="24"
                rx="3.25"
                fill="currentColor"
                fillOpacity="0.82"
            />
            <rect
                x="11.5"
                y="14.75"
                width="13"
                height="6.5"
                rx="2.5"
                fill="currentColor"
            />
        </svg>
    );
}
