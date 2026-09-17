export default function Checkbox({ className = '', ...props }) {
    return (
        <input
            {...props}
            type="checkbox"
            className={
                'rounded border-gray-700 bg-gray-900 text-sky-500 shadow-sm focus:ring-sky-500 ' +
                className
            }
        />
    );
}
